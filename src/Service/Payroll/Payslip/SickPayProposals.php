<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollRateSource;
use App\Enum\Payroll\SickPayOrigin;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Agreement\PastSickLeave;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayHistory;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Agreement\SickPayProposal;
use App\Service\Payroll\Agreement\SickPayRight;
use App\Service\Payroll\Engine\SickPayFloor;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;

/**
 * « Proposer le maintien » of the « Absences » card (step 9A.9a): the arrest of the payslip, proposed by AgreementSickPay
 * with the counters replayed from the arrests of the employee's validated payslips (SickPayHistory), turned into hours of
 * the month (SickPayMonth), each period on its rubrique: the law's on 1220 (90 %) and 1225 (two thirds), the agreement's
 * on 1221 and 1226 - found by base `sick_pay`, source and path, never by code. Under a guarantee of the net (787) the hours are those of the
 * guaranteed days, whose complement the engine then looks for (PayslipNetGuarantee). The IJSS stay the student's to enter.
 */
final readonly class SickPayProposals
{
    /** The paths of the regulatory rates the legal periods' rubriques read (`social.sick_pay.employer_complement`). */
    public const array LEGAL_PERIOD_PATHS = ['first_period_rate' => 1, 'second_period_rate' => 2];

    public function __construct(
        private MonthlyPayslipRepository $payslips,
        private PayrollEstablishmentRepository $establishments,
        private RegulatoryReader $regulatory,
    ) {
    }

    /**
     * @return array{proposal: SickPayProposal, month: SickPayMonth, counters: SickPayCounters, clause: ?SickPayClause}
     *
     * @throws \LogicException when a value the proposal reads is missing
     */
    public function propose(Employee $employee, \DateTimeImmutable $month, SickLeave $leave): array
    {
        $past = self::pastArrests($this->payslips, $employee, $month);

        return self::proposeOf($employee, $this->establishments->findOfDossier($employee->getDossier())?->getAgreement(), $month, $leave, $past, $this->regulatory->of($employee->getDossier())->at(...));
    }

    /**
     * propose() on what it reads from the dossier, given (the validator of a dossier built with Claude proposes for
     * employees in memory, step 10.4b): the agreement, the arrests of the employee's validated payslips with their month,
     * and the regulatory values of a day.
     *
     * @param list<array{month: \DateTimeImmutable, leave: SickLeave}> $past
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot         $regulatoryAt
     *
     * @return array{proposal: SickPayProposal, month: SickPayMonth, counters: SickPayCounters, clause: ?SickPayClause}
     *
     * @throws \LogicException when a value the proposal reads is missing
     */
    public static function proposeOf(Employee $employee, ?CollectiveAgreement $agreement, \DateTimeImmutable $month, SickLeave $leave, array $past, \Closure $regulatoryAt): array
    {
        $earlier = [];
        foreach ($past as $row) {
            if ($row['leave']->from < $leave->from) {
                [$legal, $clause, $category] = self::regimes($employee, $agreement, $row['month'], $row['leave']->from, $regulatoryAt);
                $earlier[] = new PastSickLeave($row['leave']->from, $row['leave']->to, $row['month'], $legal, $clause, $category, $row['leave']->nature);
            }
        }
        [$legal, $clause, $category] = self::regimes($employee, $agreement, $month, $leave->from, $regulatoryAt);
        $counters = SickPayHistory::counters($earlier, $employee->getHiredOn(), $leave->from, $legal->rollingMonths, $clause?->rollingMonths, $clause?->isCalendarYear() ?? false);
        $proposal = AgreementSickPay::propose($legal, $clause, $category, $employee->getHiredOn(), $leave->from, $leave->to, $counters, $leave->nature);

        return ['proposal' => $proposal, 'month' => SickPayMonth::of($proposal, $month, $employee->termsAt(PayslipBook::payDay($month))->getMonthlyHours()), 'counters' => $counters, 'clause' => $clause];
    }

    /**
     * What the law pays on the month's days a guarantee of the net pays, the floor of that guarantee (step 9B.4); null
     * without an arrest or such a clause on the payslip's day - nothing more is then read -, or without a guaranteed day.
     *
     * @param \Closure(): list<array{month: \DateTimeImmutable, leave: SickLeave}> $past         the arrests of the employee's validated payslips
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot                      $regulatoryAt
     */
    public static function legalFloor(Employee $employee, ?CollectiveAgreement $agreement, \DateTimeImmutable $month, ?SickLeave $leave, \Closure $past, \Closure $regulatoryAt): ?SickPayFloor
    {
        if (null === $leave || null === $agreement || true !== AgreementTerms::at($agreement, $regulatoryAt(PayslipBook::payDay($month)))->sickPay()?->guaranteesNet()) {
            return null;
        }
        $daily = SickPayMonth::dailyHours($employee->termsAt(PayslipBook::payDay($month))->getMonthlyHours());
        $guaranteed = 0;
        $periods = [];
        foreach (self::proposeOf($employee, $agreement, $month, $leave, $past(), $regulatoryAt)['proposal']->days as $day) {
            if (SickPayOrigin::Agreement !== $day->retained?->origin || $day->day->format('Y-m') !== $month->format('Y-m')) {
                continue;
            }
            ++$guaranteed;
            if (null !== $day->legal) {
                $periods[$day->legal->period] ??= ['rate' => $day->legal->rate, 'hours' => BigDecimal::zero(), 'days' => 0];
                ++$periods[$day->legal->period]['days'];
                if (WorkingDays::isWorking($day->day)) {
                    $periods[$day->legal->period]['hours'] = $periods[$day->legal->period]['hours']->plus($daily);
                }
            }
        }

        return 0 === $guaranteed ? null : new SickPayFloor($guaranteed, array_values($periods));
    }

    /**
     * The arrests the employee's validated payslips before that month carried.
     *
     * @return list<array{month: \DateTimeImmutable, leave: SickLeave}>
     */
    public static function pastArrests(MonthlyPayslipRepository $payslips, Employee $employee, \DateTimeImmutable $month): array
    {
        $past = [];
        foreach ($payslips->findValidatedBetween($employee, $employee->getHiredOn()->modify('first day of this month'), $month) as $payslip) {
            $stored = PayslipElements::fromArray($payslip->getElements())->sickLeave;
            if (null !== $stored) {
                $past[] = ['month' => $payslip->getMonth(), 'leave' => $stored];
            }
        }

        return $past;
    }

    /**
     * The hours of each sick pay rubrique of the plan for the month: those the proposal pays, zero hours left out, and
     * the periods it pays that no rubrique of the plan carries.
     *
     * @param list<PayrollItemSpec> $plan
     *
     * @return array{hours: array<string, BigDecimal>, codes: list<string>, missing: list<SickPayRight>}
     */
    public static function hoursByCode(SickPayMonth $month, array $plan): array
    {
        $hours = [];
        $codes = [];
        $missing = [];
        foreach ($plan as $spec) {
            if (PayrollBase::SickPay === $spec->base) {
                $codes[] = $spec->code;
            }
        }
        foreach ($month->rights() as $right) {
            $spec = self::rubrique($right, $plan);
            if (null === $spec) {
                $missing[] = $right;
            } elseif ($month->hours($right)->isPositive()) {
                $hours[$spec->code] = $month->hours($right)->strippedOfTrailingZeros();
            }
        }

        return ['hours' => $hours, 'codes' => $codes, 'missing' => $missing];
    }

    /** @param list<PayrollItemSpec> $plan */
    public static function rubrique(SickPayRight $right, array $plan): ?PayrollItemSpec
    {
        foreach ($plan as $spec) {
            $rate = $spec->employeeRate;
            $period = match (true) {
                PayrollBase::SickPay !== $spec->base => null,
                SickPayOrigin::Legal === $right->origin && PayrollRateSource::Regulatory === $rate->getSource() => self::LEGAL_PERIOD_PATHS[$rate->getReferencePath() ?? ''] ?? null,
                SickPayOrigin::Agreement === $right->origin && PayrollRateSource::Agreement === $rate->getSource() => SickPayClause::periodOfPath($rate->getReferencePath()),
                default => null,
            };
            if ($period === $right->period) {
                return $spec;
            }
        }

        return null;
    }

    /**
     * The two regimes as the payslip of that month read them: the law's terms on its pay day, the agreement's clause in
     * force that day, and the category of the employee's level on the arrest's first day.
     *
     * @param \Closure(\DateTimeImmutable): RegulatorySnapshot $regulatoryAt
     *
     * @return array{0: LegalSickPayTerms, 1: ?SickPayClause, 2: ?string}
     */
    private static function regimes(Employee $employee, ?CollectiveAgreement $agreement, \DateTimeImmutable $month, \DateTimeImmutable $firstDay, \Closure $regulatoryAt): array
    {
        $snapshot = $regulatoryAt(PayslipBook::payDay($month));
        if (null === $agreement) {
            return [LegalSickPayTerms::at($snapshot), null, null];
        }
        $level = $employee->termsAt($firstDay)->getAgreementLevel();

        return [LegalSickPayTerms::at($snapshot), AgreementTerms::at($agreement, $snapshot)->sickPay(), null === $level ? null : $agreement->getLevel($level)?->category];
    }
}
