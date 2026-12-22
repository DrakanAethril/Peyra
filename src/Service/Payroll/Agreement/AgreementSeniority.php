<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\SeniorityBonusClause;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The conventional seniority bonus of a pay day (conception § 16.3, rubrique 1015), form `grid_by_level` (3222):
 * the amount of the employee's level at the last threshold of years reached - nothing before the first one, nor
 * for a level the grid does not name (the cadres of 3222). Seniority is read from the day of hire to the pay day
 * (the month's last day): the new threshold applies from the month of the anniversary. A part-time contract
 * receives the amount prorated on its monthly hours over the clause's reference hours (`part_time:
 * prorata_hours`), rounded to the cent; a contract of more hours receives the amount as it is.
 *
 * Mode `minimum`: a bonus the company pays on its own (rubrique 1010, the usage of Menuiserie Vasseur) stands in
 * for it, and 1015 pays only the difference when that bonus is lower - nothing when it covers the conventional
 * amount.
 *
 * Form `point_multiple`, mode `entitlement` (787, art. 5.1.2, step 9B.3): the point (the minimum's base value on the pay
 * day) times the multiple of the last threshold is a year's bonus, the same for every level; its twelfth is rounded to the
 * cent, then prorated like the grid's amount. It is due whole, whatever the company pays on its own. A paid absence never
 * reduces it, nor an unpaid one of six working days at most in the month; beyond, it is reduced like the salary, by
 * the hours not paid over the month's (reduction()). Pure.
 */
final readonly class AgreementSeniority
{
    /** The company's own seniority bonus, which the conventional one in mode `minimum` completes. */
    public const string COMPANY_BONUS = '1010';

    private function __construct(
        public string $level,
        /** Whole years from the day of hire to the pay day. */
        public int $years,
        /** The last threshold reached, in years; null before the first. */
        public ?int $threshold,
        /** The grid's monthly amount at that threshold, for the clause's reference hours; zero before the first. */
        public Money $fullTime,
        /** The conventional amount of this contract: prorated on the hours of a part-time contract. */
        public Money $amount,
        /** The amount was prorated: a part-time contract. */
        public bool $prorated,
        /** The company's own bonus of the month (1010), zero when it pays none. */
        public Money $company,
        /** What 1015 pays: the conventional amount less the company's bonus in mode `minimum`, never below zero. */
        public Money $due,
        /** Form `point_multiple`: the points of a year at that threshold. */
        public ?int $multiple = null,
        /** Form `point_multiple`: a year's bonus, for the clause's reference hours. */
        public ?Money $annual = null,
    ) {
    }

    /**
     * Null when the grid gives that level no bonus (a level absent from it).
     *
     * @param ?Money $point the minimum's base value on the pay day, which the form `point_multiple` counts in
     */
    public static function of(SeniorityBonusClause $clause, string $level, \DateTimeImmutable $hiredOn, \DateTimeImmutable $payDay, BigDecimal $monthlyHours, Money $companyBonus, ?Money $point = null): ?self
    {
        $annual = [];
        if ($clause->isPointMultiple()) {
            $point ?? throw new \LogicException('A seniority bonus in points needs the value of the point (clause minimum_wage).');
            $annual = array_map(static fn (int $multiple): Money => Money::cents($point->cents * $multiple), $clause->multiples);
            $amounts = array_map(static fn (Money $year): Money => Money::euros($year->toDecimal()->dividedBy(12, 2, RoundingMode::HalfUp)), $annual);
        } else {
            $amounts = $clause->amounts[$level] ?? null;
        }
        if (null === $amounts) {
            return null;
        }
        $years = $payDay < $hiredOn ? 0 : $hiredOn->diff($payDay)->y;
        $reached = null;
        $threshold = null;
        $fullTime = Money::zero();
        foreach ($clause->thresholdsYears as $index => $from) {
            if ($years >= $from && isset($amounts[$index])) {
                $reached = $index;
                $threshold = $from;
                $fullTime = $amounts[$index];
            }
        }
        $prorated = $monthlyHours->isLessThan($clause->referenceHours);
        $amount = $prorated
            ? Money::euros($fullTime->toDecimal()->multipliedBy($monthlyHours)->dividedBy($clause->referenceHours, 2, RoundingMode::HalfUp))
            : $fullTime;
        if (SeniorityBonusClause::ENTITLEMENT === $clause->mode) {
            $companyBonus = Money::zero();
        }
        $due = $amount->minus($companyBonus);

        return new self($level, $years, $threshold, $fullTime, $amount, $prorated, $companyBonus, $due->isNegative() ? Money::zero() : $due, null === $reached ? null : $clause->multiples[$reached] ?? null, null === $reached ? null : $annual[$reached] ?? null);
    }

    /** The company's bonus is lower than the conventional amount: 1015 is its complement. */
    public function isComplement(): bool
    {
        return $this->company->isPositive() && $this->due->isPositive();
    }

    /**
     * An unpaid absence of the month leaves the bonus whole (787, art. 5.1.2: « lorsque l'absence non rémunérée n'excède pas
     * six jours ouvrables, pris en une ou plusieurs fois au cours d'un mois civil »). The payslip carries hours and, when
     * entered, the whole calendar days paid nothing, never their dates: neither the hours turned into days of work, nor
     * those calendar days less a Sunday for each complete week, may exceed the days the clause keeps.
     */
    public static function keepsThrough(int $daysKept, BigDecimal $unpaidHours, BigDecimal $dailyHours, int $unpaidCalendarDays): bool
    {
        return $unpaidHours->isLessThanOrEqualTo($dailyHours->multipliedBy($daysKept))
            && $unpaidCalendarDays - intdiv($unpaidCalendarDays, 7) <= $daysKept;
    }

    /** What an amount loses with so much of the month not paid (hours, or calendar days outside the contract), at most itself. */
    public static function reduction(Money $amount, BigDecimal $unpaid, BigDecimal $month): Money
    {
        $lost = Money::euros($amount->toDecimal()->multipliedBy($unpaid)->dividedBy($month, 2, RoundingMode::HalfUp));

        return $lost->compareTo($amount) > 0 ? $amount : $lost;
    }
}
