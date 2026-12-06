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
 * amount. Pure.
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
        /** What 1015 pays: the conventional amount less the company's bonus, never below zero. */
        public Money $due,
    ) {
    }

    /** Null when the grid gives that level no bonus (a level absent from it). */
    public static function of(SeniorityBonusClause $clause, string $level, \DateTimeImmutable $hiredOn, \DateTimeImmutable $payDay, BigDecimal $monthlyHours, Money $companyBonus): ?self
    {
        $amounts = $clause->amounts[$level] ?? null;
        if (null === $amounts) {
            return null;
        }
        $years = $payDay < $hiredOn ? 0 : $hiredOn->diff($payDay)->y;
        $threshold = null;
        $fullTime = Money::zero();
        foreach ($clause->thresholdsYears as $index => $from) {
            if ($years >= $from && isset($amounts[$index])) {
                $threshold = $from;
                $fullTime = $amounts[$index];
            }
        }
        $prorated = $monthlyHours->isLessThan($clause->referenceHours);
        $amount = $prorated
            ? Money::euros($fullTime->toDecimal()->multipliedBy($monthlyHours)->dividedBy($clause->referenceHours, 2, RoundingMode::HalfUp))
            : $fullTime;
        $due = $amount->minus($companyBonus);

        return new self($level, $years, $threshold, $fullTime, $amount, $prorated, $companyBonus, $due->isNegative() ? Money::zero() : $due);
    }

    /** The company's bonus is lower than the conventional amount: 1015 is its complement. */
    public function isComplement(): bool
    {
        return $this->company->isPositive() && $this->due->isPositive();
    }
}
