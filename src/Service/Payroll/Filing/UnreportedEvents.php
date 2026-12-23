<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Shared\Portal\WorkingDays;

/**
 * « À signaler » (lot 13, § 6.5): the exits recorded and the sick leaves typed on a payslip that nobody reported, of the
 * dossier's month - and of the month before only while their delay runs, counted from the event itself. It says what is
 * there to report, never that anything is late: an older month of an existing dossier shows nothing. Read inside the
 * dossier's context.
 */
final readonly class UnreportedEvents
{
    public function __construct(private SocialEventReader $reader, private MonthlyPayslipRepository $payslips)
    {
    }

    /** @return list<array{nature: SocialFilingNature, employee: Employee}> by name, the exits first */
    public function of(Dossier $dossier, SocialEvents $events): array
    {
        $today = $dossier->getDossierDate();
        $month = $today->modify('first day of this month');
        $previous = $month->modify('-1 month');
        $days = $this->reader->dueDays($dossier);
        $isListed = static fn (\DateTimeImmutable $day): bool => $day <= $today && ($day >= $month || ($day >= $previous && null !== $days && $today <= WorkingDays::after($day, $days)));

        $employees = $this->reader->employees($dossier);
        $rows = [];
        foreach ($employees as $employee) {
            $exitOn = $employee->getExitOn();
            if (null !== $exitOn && $isListed($exitOn) && $events->reportedEnd($employee->getRegistrationNumber())?->end->on != $exitOn) {
                $rows[] = ['nature' => SocialFilingNature::ContractEnd, 'employee' => $employee];
            }
        }
        $payslips = [$this->payslips->findOfMonth($dossier, $month), $this->payslips->findOfMonth($dossier, $previous)];
        foreach ($employees as $employee) {
            foreach ($payslips as $rank => $ofMonth) {
                $payslip = $ofMonth[(int) $employee->getId()] ?? null;
                $leave = null === $payslip ? null : PayslipElements::fromArray($payslip->getElements())->sickLeave;
                // A leave the month's own payslip carries is the month's, wherever it began.
                if (null !== $leave && $leave->from <= $today && (0 === $rank || $isListed($leave->from)) && [] === $events->leavesTouching($leave->from, $leave->to, $employee->getRegistrationNumber())) {
                    $rows[] = ['nature' => SocialFilingNature::SickLeave, 'employee' => $employee];
                    break;
                }
            }
        }

        return $rows;
    }
}
