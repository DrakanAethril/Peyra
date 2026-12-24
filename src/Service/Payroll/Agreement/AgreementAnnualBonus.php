<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\Employee;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Agreement\Clause\AnnualBonusClause;
use App\Service\Payroll\Agreement\Clause\PaidBreakClause;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Hiring\HiringChecklist;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The annual bonus an agreement pays an employee on the payslip of the month of payment (clause `annual_bonus`, step 9E.3; 2216, art.
 * 3.6): what a month of base pay is worth, from the fiche alone. None in another month, before the seniority asked on the day of the
 * payment, or without a contract in force that day. The base salary is the one of the month of reference - for a part-time
 * employee the hourly rate of that month for the average hours of the contract over the twelve months before the payment (art.
 * 6.4.3) - and its paid break is counted beside it. The absences are the payslip's to say (PayslipCalculator).
 *
 * A contract that ends before the payment for a reason that keeps the bonus (art. 3.6.2: a retirement either way, an economic
 * dismissal; a death is no reason of exit in Peyra) pays it in proportion on its last payslip (step 9E.6): a twelfth of the base pay
 * of the period of reference, from the month of the last payment - a year ending the month before the next - to the contract's last day,
 * read on the fiche by calendar days; the payslip keeps the figure entered in its place. Pure.
 */
final readonly class AgreementAnnualBonus
{
    /** Whose bonus is due in proportion although the contract ended before the payment (art. 3.6.2). */
    private const array IN_PROPORTION = [ExitReason::Retirement, ExitReason::MandatoryRetirement, ExitReason::EconomicDismissal];

    public function __construct(
        public AnnualBonusClause $clause,
        /** The first day of the month of reference. */
        public \DateTimeImmutable $reference,
        public Money $base,
        /** The paid break of those hours; zero without the clause. */
        public Money $break,
        /** The average hours of a part-time contract; null when the salary of the month of reference is taken as it is. */
        public ?BigDecimal $averageHours = null,
        /** The last day of the period of reference of a bonus in proportion: `$reference` is then its first one, `$base` its base pay, break included. */
        public ?\DateTimeImmutable $until = null,
    ) {
    }

    /** @param \DateTimeImmutable $month the first day of the month paid */
    public static function of(?CollectiveAgreement $agreement, ?AgreementTerms $terms, Employee $employee, \DateTimeImmutable $month): ?self
    {
        $clause = $terms?->annualBonus();
        $payDay = $month->modify('last day of this month');
        $exit = $employee->getExitOn();
        if (null !== $terms && null !== $clause && null !== $exit && $exit >= $month && $exit <= $payDay && self::isOwedInPart($clause, $employee)) {
            return self::inPart($clause, $terms->paidBreak(), $employee, $exit);
        }
        if (null === $agreement || null === $terms || null === $clause || (int) $month->format('n') !== $clause->paymentMonth || !self::hasSeniority($clause, $employee, $payDay) || (null !== $exit && $exit < $payDay)) {
            return null;
        }
        $reference = $month->setDate((int) $month->format('Y') - ($clause->referenceMonth > $clause->paymentMonth ? 1 : 0), $clause->referenceMonth, 1);
        $then = $reference->modify('last day of this month');
        $paid = PayslipEmployee::at($employee, $then);
        $average = WorkingTime::PartTime === $employee->termsAt($then)->getWorkingTime() ? self::averageHours($employee, $month) : null;
        if (null === $average || $average->isEqualTo($paid->monthlyHours)) {
            return new self($clause, $reference, $paid->baseSalary, self::breakOf($terms->paidBreak(), $paid->monthlyHours, $paid));
        }

        return new self($clause, $reference, Money::euros($paid->hourlyRate()->multipliedBy($average), RoundingMode::HalfUp), self::breakOf($terms->paidBreak(), $average, $paid), $average);
    }

    private static function inPart(AnnualBonusClause $clause, ?PaidBreakClause $break, Employee $employee, \DateTimeImmutable $exit): self
    {
        // The last month of payment that began on or before the exit; one that ends in it is paid for the twelve months before.
        $payment = (int) $exit->format('n') === $clause->paymentMonth;
        $from = $exit->setDate((int) $exit->format('Y') - ($payment || (int) $exit->format('n') < $clause->paymentMonth ? 1 : 0), $clause->paymentMonth, 1)->setTime(0, 0);
        $until = $payment ? $exit->modify('last day of previous month')->setTime(0, 0) : $exit->setTime(0, 0);
        $from = max($from, $employee->getHiredOn()->setTime(0, 0));

        return new self($clause, $from, self::basePay($break, $employee, $from, $until), Money::zero(), until: $until);
    }

    /** The base salary and its paid break over some days, as the fiche says them: each month by its calendar days, to the cent. */
    public static function basePay(?PaidBreakClause $break, Employee $employee, \DateTimeImmutable $from, \DateTimeImmutable $to): Money
    {
        $total = Money::zero();
        $worth = [];
        for ($first = $from->modify('first day of this month'); $first <= $to; $first = $first->modify('+1 month')) {
            $cents = 0;
            $days = (int) $first->format('t');
            for ($d = 0; $d < $days; ++$d) {
                $day = $first->modify(\sprintf('+%d days', $d));
                if ($day < $from || $day > $to) {
                    continue;
                }
                $paid = $employee->termsAt($day);
                $worth[spl_object_id($paid)] ??= (static function () use ($break, $employee, $day): Money {
                    $at = PayslipEmployee::at($employee, $day);

                    return $at->baseSalary->plus(self::breakOf($break, $at->monthlyHours, $at));
                })();
                $cents += $worth[spl_object_id($paid)]->cents;
            }
            $total = $total->plus(Money::euros(BigDecimal::of($cents)->dividedBy($days * 100, 2, RoundingMode::HalfUp)));
        }

        return $total;
    }

    /** Whether the contract ends before the payment for a reason that keeps the bonus in proportion. */
    private static function isOwedInPart(AnnualBonusClause $clause, Employee $employee): bool
    {
        $exit = $employee->getExitOn();

        return null !== $exit && \in_array($employee->getExitReason(), self::IN_PROPORTION, true) && self::hasSeniority($clause, $employee, $exit)
            && !((int) $exit->format('n') === $clause->paymentMonth && $exit->format('Y-m-d') === $exit->format('Y-m-t'));
    }

    /** What a month of base pay is worth: the base salary and its break. */
    public function month(): Money
    {
        return $this->base->plus($this->break);
    }

    /** The paid break of some hours of a contract, at its hourly rate, as the payslip's own line; none under a forfait in days. */
    public static function breakOf(?PaidBreakClause $break, BigDecimal $hours, PayslipEmployee $paid): Money
    {
        return null === $break || null !== $paid->forfaitDays ? Money::zero() : Money::euros($break->hoursOf($hours)->multipliedBy($paid->hourlyRate()), RoundingMode::HalfUp);
    }

    private static function hasSeniority(AnnualBonusClause $clause, Employee $employee, \DateTimeImmutable $day): bool
    {
        return HiringChecklist::addMonths($employee->getHiredOn(), $clause->seniorityMonths) <= $day;
    }

    /**
     * The monthly hours of the contract over the twelve months before that one, two decimals: a month whose hours change
     * counts each of them for its days, one before the hire counts for nothing.
     */
    private static function averageHours(Employee $employee, \DateTimeImmutable $month): BigDecimal
    {
        $hours = BigDecimal::zero();
        $weight = BigDecimal::zero();
        for ($i = 1; $i <= 12; ++$i) {
            $first = $month->modify(\sprintf('-%d months', $i));
            $days = (int) $first->format('t');
            $sum = BigDecimal::zero();
            $worked = 0;
            for ($d = 0; $d < $days; ++$d) {
                $day = $first->modify(\sprintf('+%d days', $d));
                if ($day >= $employee->getHiredOn()) {
                    $sum = $sum->plus($employee->termsAt($day)->getMonthlyHours());
                    ++$worked;
                }
            }
            $hours = $hours->plus($sum->dividedBy($days, 10, RoundingMode::HalfUp));
            $weight = $weight->plus(BigDecimal::of($worked)->dividedBy($days, 10, RoundingMode::HalfUp));
        }

        return $hours->dividedBy($weight, 2, RoundingMode::HalfUp);
    }
}
