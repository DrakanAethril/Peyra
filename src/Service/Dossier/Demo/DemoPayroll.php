<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\PayrollMonthClosure;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Audit\AuditAction;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollItemRepository;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Audit\AuditTrail;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\PublicHolidayMonth;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Statement\PaidLeaveProvision;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The demonstration's payroll (review 4.7a of lot 4; fixtures/demo/payslips.yaml), written through the
 * payroll's own doors, month after month: every payslip of the month calculated from its elements (and
 * the rubriques removed by hand) and validated on the month's last day (PayslipBook), the month closed - each closing checked as « Clore le
 * mois » checks it -, then the month's entry and its payments (salaries, each body's contributions, the
 * withholding tax) built by the payroll (PayrollPosting, PayrollEntries), handed to the accounting gateway
 * in the bank journal of the salaries - into the brouillard: DemoInstaller validates them with the other
 * entries, by date, so that the numbering stays chronological. Nothing here calculates a payslip or an entry.
 *
 * The paid leave of a month (step 9A.13) is entered as the « Éléments du mois » card takes it: its gross pay of the
 * reference period is the file's, for the months before the dossier, plus the validated payslips' of the period - their
 * gross less what the tenth does not count, as the provision for paid leave reads it (PaidLeaveProvisions).
 *
 * @phpstan-import-type LeaveSpec from DemoPayslipFile
 * @phpstan-import-type LeftLeaveSpec from DemoPayslipFile
 */
final readonly class DemoPayroll
{
    public function __construct(
        private PayslipBook $book,
        private PayrollStatementsReader $statements,
        private PayrollPosting $posting,
        private AccountingGateway $gateway,
        private JournalRepository $journals,
        private AuditTrail $auditTrail,
        private EntityManagerInterface $entityManager,
        private MonthlyPayslipRepository $payslips,
        private PayrollItemRepository $items,
        private RegulatoryReader $regulatory,
        private EmployeeRepository $employees,
        private EmployeeSheet $sheet,
        private SickPayProposals $sickPay,
    ) {
    }

    /**
     * Inside the dossier's context; flushes month by month.
     *
     * @param string $bank the journal the salaries and the contributions go out by (`bank` of payroll.yaml)
     *
     * @return list<int> the entries the payroll wrote, in the brouillard
     */
    public function install(Dossier $dossier, DemoPayslipFile $file, string $bank, string $actor): array
    {
        $written = [];
        foreach ($file->months as $entry) {
            $month = $entry['month'];
            if ($entry['contributionsOnly']) {
                array_push($written, ...$this->post($dossier, $month, $bank, null, $entry['contributionsPaidOn'], $actor, false));
                continue;
            }
            $payDay = PayslipBook::payDay($month);
            foreach ($entry['withholding'] as $number => $rate) {
                $this->receiveRate($dossier, (string) $number, $rate, $actor);
            }
            foreach ($this->book->employeesOf($dossier, $month) as $employee) {
                $number = $employee->getRegistrationNumber();
                $elements = $entry['elements'][$number] ?? new PayslipElements();
                $elements = new PayslipElements(
                    $elements->quantities,
                    $elements->amounts,
                    $elements->rates,
                    isset($entry['leave'][$number]) ? $this->paidLeave($dossier, $employee, $month, $payDay, $entry['leave'][$number]) : null,
                    unpaidDays: $elements->unpaidDays,
                    compensatoryLeave: isset($entry['leftLeaves'][$number]) ? $this->leftLeave($dossier, $employee, $month, $entry['leftLeaves'][$number]) : null,
                    severance: $entry['severances'][$number] ?? null,
                    sickLeave: $entry['sickLeaves'][$number] ?? null,
                    absenceMethod: $file->absenceMethod,
                    publicHolidays: $this->publicHolidays($employee, $month, $elements),
                );
                if (\in_array($number, $entry['propose'], true)) {
                    $elements = $this->proposed($dossier, $employee, $month, $elements);
                }
                $payslip = $this->book->record($employee, $month, $elements, new PayslipAdjustments($entry['removed'][$number] ?? []));
                $this->entityManager->flush();
                $refusal = $this->book->validate($payslip, $actor, null, $payDay);
                if (null !== $refusal) {
                    throw new \InvalidArgumentException(\sprintf('payslips.yaml : %s, %s : %s', $month->format('Y-m'), $employee->getRegistrationNumber(), $refusal));
                }
                $this->entityManager->flush();
            }
            $this->close($dossier, $month, $actor);
            if ($entry['post']) {
                array_push($written, ...$this->post($dossier, $month, $bank, $entry['salariesPaidOn'], $entry['contributionsPaidOn'], $actor));
            }
        }

        return $written;
    }

    /** @return array<string, PublicHolidayEntry> the public holidays of the file, read by the card's own rule (step 9D.4) */
    private function publicHolidays(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements): array
    {
        if ([] === $elements->publicHolidays) {
            return [];
        }
        $typed = [];
        foreach ($elements->publicHolidays as $day => $entry) {
            $typed[PublicHolidayMonth::KEY.$day] = $entry->value;
        }
        $read = PayslipElementsRules::read([], false, $typed, null, $this->book->publicHolidays($employee, $month));

        return $read['elements']->publicHolidays ?? throw new \InvalidArgumentException(\sprintf('payslips.yaml : %s, %s : public_holidays : %s', $month->format('Y-m'), $employee->getRegistrationNumber(), implode(' ', $read['errors'])));
    }

    /** The fiche receives a rate of withholding tax, through its own door: the month's payslip reads it. */
    private function receiveRate(Dossier $dossier, string $number, string $rate, string $actor): void
    {
        $employee = $this->employees->findOneByNumber($dossier, $number) ?? throw new \InvalidArgumentException('payslips.yaml : withholding : le salarié '.$number.' n’existe pas.');
        $draft = EmployeeDraft::of($employee, $employee->getTerms()[array_key_last($employee->getTerms())] ?? throw new \LogicException('An employee has terms.'));
        $draft->withholdingRate = $rate;
        $fields = $this->sheet->check($draft, $dossier, $employee) ?? throw new \InvalidArgumentException('payslips.yaml : withholding : '.$number.' : '.implode(' ', $draft->errors));
        $this->sheet->update($employee, $fields, $actor);
        $this->entityManager->flush();
    }

    /** « Proposer le maintien » of the « Absences » card, as the payslips' screen answers it: the hours of the sick pay rubriques filled from the sick leave. */
    private function proposed(Dossier $dossier, Employee $employee, \DateTimeImmutable $month, PayslipElements $elements): PayslipElements
    {
        $leave = $elements->sickLeave ?? throw new \InvalidArgumentException('payslips.yaml : '.$employee->getRegistrationNumber().' : « propose » demande un « sick_leave ».');
        $filled = SickPayProposals::hoursByCode($this->sickPay->propose($employee, $month, $leave)['month'], $this->book->plan($dossier));
        if ([] !== $filled['missing']) {
            throw new \InvalidArgumentException('payslips.yaml : '.$employee->getRegistrationNumber().' : le plan de paie n’a pas de rubrique pour une période du maintien.');
        }

        return $elements->withProposedHours($filled['codes'], $filled['hours']);
    }

    /**
     * A paid leave as the card takes it: the leave of the reference period before the one the pay day falls in (from
     * the 1st of June, `social.paid_leave.reference_period`), its gross pay the file's part plus the validated payslips' - or,
     * with a `since`, of the period still running, up to the month before.
     *
     * @param LeaveSpec $spec
     */
    private function paidLeave(Dossier $dossier, Employee $employee, \DateTimeImmutable $month, \DateTimeImmutable $payDay, array $spec): PaidLeave
    {
        if (null !== $spec['since']) {
            return new PaidLeave($spec['hours'], $spec['daysTaken'], $spec['daysAcquired'], $this->referenceGross($dossier, $employee, $spec['grossBefore'], $spec['since'], $month));
        }
        $values = $this->regulatory->of($dossier)->at($payDay);
        $end = PaidLeaveProvision::periodStart($payDay, $values->integer('social.paid_leave.reference_period', 'start_month'), $values->integer('social.paid_leave.reference_period', 'start_day'));

        return new PaidLeave($spec['hours'], $spec['daysTaken'], $spec['daysAcquired'], $this->referenceGross($dossier, $employee, $spec['grossBefore'], $end->modify('-1 year'), $end));
    }

    /**
     * The leave acquired and not taken at the end of a contract: its gross pay counts the validated payslips from `since` to the month before the last.
     *
     * @param LeftLeaveSpec $spec
     */
    private function leftLeave(Dossier $dossier, Employee $employee, \DateTimeImmutable $month, array $spec): PaidLeave
    {
        return new PaidLeave($spec['hours'], $spec['daysTaken'], $spec['daysAcquired'], $this->referenceGross($dossier, $employee, $spec['grossBefore'], $spec['since'], $month));
    }

    /** The file's gross pay plus the validated payslips' of the months from `$from` to the one before `$until`, less what the tenth does not count. */
    private function referenceGross(Dossier $dossier, Employee $employee, Money $gross, \DateTimeImmutable $from, \DateTimeImmutable $until): Money
    {
        $outsideTenth = [];
        foreach ($this->items->findPlan($dossier) as $item) {
            if ($item->getBase()->isOutsideLeaveTenth()) {
                $outsideTenth[] = $item->getCode();
            }
        }
        foreach ($this->payslips->findValidatedBetween($employee, $from->modify('first day of this month'), $until->modify('first day of this month')) as $payslip) {
            $frozen = PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
            $gross = $gross->plus($frozen->gross);
            foreach ($frozen->rows as $row) {
                if (\in_array($row->code, $outsideTenth, true)) {
                    $gross = $gross->minus($row->employeeAmount);
                }
            }
        }

        return $gross;
    }

    /** « Clore le mois », for a month before the dossier's date: every payslip of the month validated. */
    private function close(Dossier $dossier, \DateTimeImmutable $month, string $actor): void
    {
        $payslips = $this->book->payslipsOf($dossier, $month);
        foreach ($this->book->employeesOf($dossier, $month) as $employee) {
            if (!($payslips[(int) $employee->getId()] ?? null)?->isValidated()) {
                throw new \LogicException(\sprintf('payslips.yaml : %s : le bulletin de %s n’est pas validé.', $month->format('Y-m'), $employee->getFullName()));
            }
        }
        $this->entityManager->persist(new PayrollMonthClosure($dossier, $month, PayslipBook::payDay($month)));
        $this->auditTrail->inDossier($dossier, AuditAction::PayrollMonthClosed, $actor, \sprintf('Paie %s close', FrenchFormat::ofPeriod($month)), ['month' => $month->format('Y-m')]);
        $this->entityManager->flush();
    }

    /**
     * The month's entry (unless already written, `$withEntry` false: a month whose contributions only are paid
     * here), then the salaries and the contributions on the days given.
     *
     * @return list<int>
     */
    private function post(Dossier $dossier, \DateTimeImmutable $month, string $bankCode, ?\DateTimeImmutable $salariesOn, ?\DateTimeImmutable $contributionsOn, string $actor, bool $withEntry = true): array
    {
        $statements = $this->statements->of($dossier, $month);
        $written = [];
        if ($withEntry) {
            $proposal = $this->posting->proposal($dossier, $statements) ?? throw new \LogicException('payslips.yaml : '.$month->format('Y-m').' ne donne aucune écriture.');
            $written[] = $this->record($dossier, $proposal, $actor);
        }
        $bank = $this->journals->findOneByCode($dossier, $bankCode);
        $bankAccount = $bank?->getCounterpartAccount()?->getNumber() ?? throw new \InvalidArgumentException(\sprintf('payroll.yaml : bank : « %s » n’est pas un journal de banque du dossier.', $bankCode));
        foreach ($this->posting->payments($statements) as $payment) {
            $on = 'salaries' === $payment['key'] ? $salariesOn : $contributionsOn;
            if (null !== $on) {
                $written[] = $this->record($dossier, PayrollEntries::payment($payment['account'], $payment['amount'], $bankCode, $bankAccount, $on, $payment['document'], $payment['label']), $actor);
            }
        }
        $this->entityManager->flush();

        return array_map(static fn (Entry $entry): int => (int) $entry->getId(), $written);
    }

    private function record(Dossier $dossier, PieceProposal $proposal, string $actor): Entry
    {
        $check = $this->posting->check($dossier, $proposal);
        if (!$check->isWritable() || null === $check->grid) {
            throw new \InvalidArgumentException(\sprintf('payslips.yaml : l’écriture %s est refusée : %s', $proposal->document, implode(' ', $check->errors)));
        }

        return $this->gateway->record($dossier, new EntryProposal(AccountingModule::Payroll, $check->grid->draft, $proposal->document), $actor);
    }
}
