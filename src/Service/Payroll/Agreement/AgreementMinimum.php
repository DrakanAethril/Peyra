<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The conventional minimum of a level on a pay day (conception § 16.3): the level's monthly minimum - the amount of
 * the form `monthly_amount` (3222), the twelfth of the annual one of `annual_points` (787) - for the clause's reference hours, prorated on the monthly hours of the contract and
 * rounded to the cent, to be compared with the base salary (`compared_with: [base_salary]`, the only element
 * the form accepts). A minimum whose hourly rate, rounded to the cent as the SMIC control reads the
 * salary's, is under the SMIC is said: the SMIC applies, and the SMIC control of the card is the one that
 * holds. Pure.
 */
final readonly class AgreementMinimum
{
    private function __construct(
        public string $level,
        /** The level's monthly minimum for the clause's reference hours (an apprentice's minimum reads it). */
        public Money $fullTime,
        /** The minimum of this contract: the full-time minimum × the contract's hours ÷ the reference hours. */
        public Money $amount,
        public bool $smicApplies,
    ) {
    }

    /** Null when the grid has no minimum for that level. */
    public static function of(MinimumWageClause $clause, string $level, BigDecimal $monthlyHours, BigDecimal $smicHourly): ?self
    {
        $fullTime = $clause->amountFor($level);
        if (null === $fullTime) {
            return null;
        }
        $hourly = $fullTime->toDecimal()->dividedBy($clause->referenceHours, 2, RoundingMode::HalfUp);

        return new self($level, $fullTime, self::prorated($clause, $fullTime, $monthlyHours), $hourly->isLessThan($smicHourly));
    }

    /** A full-time minimum on the hours of a contract, to the cent. */
    public static function prorated(MinimumWageClause $clause, Money $fullTime, BigDecimal $monthlyHours): Money
    {
        return Money::euros($fullTime->toDecimal()->multipliedBy($monthlyHours)->dividedBy($clause->referenceHours, 2, RoundingMode::HalfUp));
    }

    public function isMetBy(Money $baseSalary): bool
    {
        return $baseSalary->compareTo($this->amount) >= 0;
    }
}
