<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Shared\FrenchFormat;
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
        /** What the modality of the working time raises it to, `$amount` included, in percent (1486, step 9C.1); null: not raised. */
        public ?BigDecimal $raisedTo = null,
        public ?string $modality = null,
    ) {
    }

    /** Null when the grid has no minimum for that level. The terms' modality may raise it; `$fullTime` stays the grid's. */
    public static function of(MinimumWageClause $clause, string $level, BigDecimal $monthlyHours, BigDecimal $smicHourly, ?WorkingTimeModality $modality = null): ?self
    {
        $fullTime = $clause->amountFor($level);
        if (null === $fullTime) {
            return null;
        }
        $percent = $modality?->percentFor($level);
        $raised = null === $percent ? $fullTime : Money::euros($fullTime->toDecimal()->multipliedBy($percent)->dividedBy(100, 2, RoundingMode::HalfUp));
        $hourly = $raised->toDecimal()->dividedBy($clause->referenceHours, 2, RoundingMode::HalfUp);

        return new self($level, $fullTime, self::prorated($clause, $raised, $monthlyHours), $hourly->isLessThan($smicHourly), $percent, null === $percent ? null : $modality->label);
    }

    /** « du niveau IC2.3 », followed by what raises it. */
    public function levelText(): string
    {
        return null === $this->raisedTo ? $this->level : \sprintf('%s porté à %s %% (%s)', $this->level, FrenchFormat::number($this->raisedTo), $this->modality);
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
