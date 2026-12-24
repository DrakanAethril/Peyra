<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollMonthClosure;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Audit\AuditAction;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The payroll of a construction, through the payroll's own doors (conception § 17.5.2 and § 17.5.3, step 10.8a): an
 * employee hired as the fiche hires one, later conditions as the fiche saves them, an end of contract as « Fin de
 * contrat » records it, and a month of pay as DemoPayroll writes one - each card read by its rules, each payslip
 * recorded and validated on the month's last day, the month closed. The months of the opening stop there (their debts
 * are in the opening balance); a chunk `paie` posts each month's entry into the brouillard (PayrollPosting, the gateway),
 * validated with its month at assembly, its payments made there on the scenario's days. Nothing here computes a payslip.
 *
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 */
final readonly class DossierBuildPayroll
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EmployeeSheet $employees,
        private EmployeeRepository $employeeRepository,
        private EmployeeExits $exits,
        private PayslipBook $book,
        private SickPayProposals $sickPay,
        private PayrollStatementsReader $statements,
        private PayrollPosting $posting,
        private AccountingGateway $gateway,
        private AuditTrail $auditTrail,
    ) {
    }

    /** A chunk `paie`: its hires, its later conditions, its ends of contract, then each month paid, closed and posted. */
    public function install(Dossier $template, PayrollChunk $chunk, User $by): void
    {
        foreach ($chunk->hires as $hire) {
            $this->hire($template, $hire['drafts'], $by);
        }
        foreach ($chunk->terms as $row) {
            $what = 'Les conditions de '.$row['number'];
            $employee = $this->employeeRepository->findOneByNumber($template, $row['number']) ?? throw DossierBuildInstallFailed::door($what, ['aucun salarié ne porte ce matricule.']);
            $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
            $draft->termsFrom = $row['from']->format('Y-m-d');
            $draft->baseSalary = $row['salary']->cents;
            $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
            $fields = $this->employees->check($draft, $template, $employee) ?? throw DossierBuildInstallFailed::door($what, $draft->errors);
            $this->employees->update($employee, $fields, $by);
            $this->entityManager->flush();
        }
        foreach ($chunk->exits as $row) {
            $what = 'La sortie de '.$row['number'];
            $employee = $this->employeeRepository->findOneByNumber($template, $row['number']) ?? throw DossierBuildInstallFailed::door($what, ['aucun salarié ne porte ce matricule.']);
            $draft = clone $row['draft'];
            $fields = $this->exits->check($draft, $employee) ?? throw DossierBuildInstallFailed::door($what, $draft->errors);
            $refusal = $this->exits->refusal($employee, $fields);
            if (null !== $refusal) {
                throw DossierBuildInstallFailed::door($what, [$refusal]);
            }
            $this->exits->record($employee, $fields, $by);
            $this->entityManager->flush();
        }
        $months = $chunk->months;
        usort($months, static fn (array $a, array $b): int => $a['month'] <=> $b['month']);
        foreach ($months as $month) {
            $this->month($template, $month, $by);
            $this->post($template, $month['month'], $by);
        }
    }

    /**
     * An employee hired, then each later conditions, as the fiche checks and saves them.
     *
     * @param list<EmployeeDraft> $drafts the hire first
     */
    public function hire(Dossier $template, array $drafts, User $by): void
    {
        $employee = null;
        foreach ($drafts as $typed) {
            $draft = clone $typed;
            $fields = $this->employees->check($draft, $template, $employee) ?? throw DossierBuildInstallFailed::door('Le salarié '.$draft->registrationNumber, $draft->errors);
            if (null === $employee) {
                $employee = $this->employees->create($template, $fields, $by);
            } else {
                $this->employees->update($employee, $fields, $by);
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A month of pay, as AnswerGestures plays one: each card read by its rules (the maintien proposed), the payslip
     * recorded and validated on the month's last day, the month closed as « Clore le mois » leaves it.
     *
     * @param PayrollMonth $gesture
     */
    public function month(Dossier $template, array $gesture, User $by): void
    {
        $month = $gesture['month'];
        $what = 'La paie de '.FrenchFormat::ofPeriod($month);
        $plan = $this->book->plan($template);
        $payDay = PayslipBook::payDay($month);
        foreach ($this->book->employeesOf($template, $month) as $employee) {
            $number = $employee->getRegistrationNumber();
            $last = PayslipBook::lastEntries($employee, $month, $plan, $this->book->annualBonus($employee, $month));
            $read = PayslipElementsRules::read(PayslipElementFields::of($plan, $last), PayslipElementFields::takesPaidLeave($plan), $gesture['typed'][$number] ?? [], $last, $this->book->publicHolidays($employee, $month));
            $elements = $read['elements'] ?? throw DossierBuildInstallFailed::door($what.' ('.$number.')', $read['errors']);
            if (\in_array($number, $gesture['propose'], true)) {
                $elements = $this->proposed($employee, $month, $elements, $plan, $what.' ('.$number.')');
            }
            $payslip = $this->book->record($employee, $month, $elements, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            $this->entityManager->flush();
            $refusal = $this->book->validate($payslip, $by, null, $payDay);
            if (null !== $refusal) {
                throw DossierBuildInstallFailed::door($what.' ('.$number.')', [$refusal]);
            }
            $this->entityManager->flush();
        }
        $this->entityManager->persist(new PayrollMonthClosure($template, $month, $payDay));
        $this->auditTrail->inDossier($template, AuditAction::PayrollMonthClosed, $by, \sprintf('Paie %s close', FrenchFormat::ofPeriod($month)), ['month' => $month->format('Y-m')]);
        $this->entityManager->flush();
    }

    /** The month's entry, as the payroll proposes it, into the brouillard (PAIE-AAAA-MM), unless it already stands. */
    private function post(Dossier $template, \DateTimeImmutable $month, User $by): void
    {
        $what = 'L’écriture de paie de '.FrenchFormat::ofPeriod($month);
        if ([] !== $this->posting->standing($template, PayrollEntries::monthDocument($month))) {
            return;
        }
        $proposal = $this->posting->proposal($template, $this->statements->of($template, $month)) ?? throw DossierBuildInstallFailed::door($what, ['la paie ne propose aucune écriture.']);
        $check = $this->posting->check($template, $proposal);
        if (!$check->isWritable() || null === $check->grid) {
            throw DossierBuildInstallFailed::door($what, $check->errors);
        }
        try {
            $this->gateway->record($template, new EntryProposal(AccountingModule::Payroll, $check->grid->draft, $proposal->document), $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door($what, $refused->errors);
        }
        $this->entityManager->flush();
    }

    /** @param list<PayrollItemSpec> $plan */
    private function proposed(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, string $what): PayslipElements
    {
        $leave = $elements->sickLeave ?? throw DossierBuildInstallFailed::door($what, ['le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.']);
        try {
            $proposal = $this->sickPay->propose($employee, $month, $leave);
        } catch (\LogicException $error) {
            throw DossierBuildInstallFailed::door($what, [$error->getMessage()]);
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);

        return $elements->withProposedHours($filled['codes'], $filled['hours']);
    }
}
