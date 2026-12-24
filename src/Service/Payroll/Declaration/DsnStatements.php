<?php

declare(strict_types=1);

namespace App\Service\Payroll\Declaration;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\EmploymentTerms;
use App\Entity\Payroll\PayrollEstablishment;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Employee\Nir;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryReader;

/**
 * Reads what the DSN's preparatory state of a month shows (step 4.6) - its validated payslips as they
 * were frozen, their employees on the pay day, the employees the month pays, the payments it leaves -
 * and hands them to the pure DsnPreparation. Read inside the dossier's context.
 */
final readonly class DsnStatements
{
    public function __construct(
        private PayrollStatementsReader $reader,
        private MonthlyPayslipRepository $payslips,
        private PayslipBook $book,
        private SocialSchedule $schedule,
        private PayrollEstablishmentRepository $establishments,
        private RegulatoryReader $regulatory,
    ) {
    }

    /** @throws MissingRegulatoryValue */
    public function of(Dossier $dossier, \DateTimeImmutable $month): DsnPreparation
    {
        $day = PayslipBook::payDay($month);
        $agreement = $this->establishments->findOfDossier($dossier)?->getAgreement();
        $individuals = [];
        foreach ($this->payslips->findValidatedOfMonth($dossier, $month) as $payslip) {
            $employee = $payslip->getEmployee();
            $terms = $employee->termsAt($day);
            $exitOn = $employee->getExitOn();
            $leaves = null !== $exitOn && $exitOn >= $month && $exitOn <= $day;
            $nir = $employee->getNir();
            $conventional = self::conventional($agreement, $terms);
            $individuals[] = new DsnIndividual(
                $employee->getRegistrationNumber(), $employee->getLastName(), $employee->getFirstName(), $employee->getSex(),
                $employee->getBirthDate(), $employee->getBirthPlace(), null === $nir ? null : Nir::format($nir),
                $employee->getContractType(), $employee->getHiredOn(), $employee->getContractEndsOn(),
                $terms->getJobTitle(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(),
                $leaves ? $exitOn : null, $leaves ? $employee->getExitReason() : null,
                PayslipSnapshot::fromArray($payslip->getFrozen() ?? []),
                $leaves ? $employee->getExitGround() : null,
                $conventional['agreementCode'],
                $conventional['conventionalStatus'],
                $conventional['positioning'],
            );
        }
        $expected = [];
        foreach ($this->book->employeesOf($dossier, $month) as $employee) {
            $expected[$employee->getRegistrationNumber()] = $employee->getLastName().' '.$employee->getFirstName();
        }
        $statements = $this->reader->of($dossier, $month);

        return DsnPreparation::of($statements, $individuals, $expected, $this->schedule->ofMonth($dossier, $statements), $agreement?->getIdcc() ?? DsnPreparation::NO_AGREEMENT);
    }

    /** @return array{agreementCode: string, conventionalStatus: ?string, positioning: ?string} where the dossier's collective agreement places these terms */
    public static function conventional(?CollectiveAgreement $agreement, EmploymentTerms $terms): array
    {
        $level = $agreement?->getLevel((string) $terms->getAgreementLevel());
        $category = null === $agreement ? null : AgreementLevelChoices::categoryOf($agreement, $terms->getAgreementLevel());

        return [
            'agreementCode' => $agreement?->getIdcc() ?? DsnPreparation::NO_AGREEMENT,
            'conventionalStatus' => $category?->label,
            'positioning' => null === $agreement || null === $level ? null : AgreementLevelChoices::classification($agreement, $level->code),
        ];
    }

    public function establishment(Dossier $dossier): ?PayrollEstablishment
    {
        return $this->establishments->findOfDossier($dossier);
    }

    /** The month of the legal duration on that day, where the establishment's collective time is longer (1979, step 9D.2). */
    public function legalHours(Dossier $dossier, \DateTimeImmutable $day): ?string
    {
        $establishment = $this->establishment($dossier);
        $agreement = $establishment?->getAgreement();

        return null === $agreement ? null : AgreementTerms::at($agreement, $this->regulatory->of($dossier)->at($day))->overtimeBands()?->legalFullTime($establishment->getMonthlyHours());
    }

    /** @throws MissingRegulatoryValue */
    public function dueOn(Dossier $dossier, \DateTimeImmutable $month): \DateTimeImmutable
    {
        return $this->schedule->dueOn($dossier, $month);
    }
}
