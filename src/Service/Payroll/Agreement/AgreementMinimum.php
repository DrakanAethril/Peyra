<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The conventional minimum of a level on a pay day (conception § 16.3): the level's monthly minimum - the amount of
 * the form `monthly_amount` (3222), the twelfth of the annual one of `annual_points` (787) - for the clause's reference hours, prorated on the monthly hours of the contract and
 * rounded to the cent, to be compared with the base salary (`compared_with: [base_salary]`). A minimum whose hourly rate, rounded to the cent as the SMIC control reads the
 * salary's, is under the SMIC is said: the SMIC applies, and the SMIC control of the card is the one that
 * holds. Pure.
 *
 * The form `hourly_rate` (1979, step 9D.1): the grid's rate times the hours of the contract, 169 for 39 hours a week. The
 * structural overtime of such a contract (OvertimeBandsClause::structuralHoursOf()) is compared at the base rate, without its
 * premium: the rate of the base salary over the hours it pays has then to reach the grid's. It is rounded to the cent like the
 * SMIC control's, for the same reason: 1 867,02 € for « 151,67 h » (151 2/3) is 12,31 € an hour, not less.
 */
final readonly class AgreementMinimum
{
    private function __construct(
        public string $level,
        /** The level's monthly minimum for the clause's reference hours - at an hourly rate, for the legal month -: an apprentice's minimum reads it. */
        public Money $fullTime,
        /** The minimum of this contract: the full-time minimum × the contract's hours ÷ the reference hours. */
        public Money $amount,
        public bool $smicApplies,
        /** What the modality of the working time raises it to, `$amount` included, in percent (1486, step 9C.1); null: not raised. */
        public ?BigDecimal $raisedTo = null,
        public ?string $modality = null,
        /** The grid's rate, for an hourly form; null for a monthly one. */
        public ?Money $rate = null,
        public ?BigDecimal $hours = null,
        /** The structural overtime inside `$hours`; null without any. */
        public ?BigDecimal $structuralHours = null,
        /** An hourly rate over the SMIC's, not merely equal to it: an apprentice's share is then of the grid's. Always true for a monthly form, read on its amount. */
        public bool $aboveSmic = true,
    ) {
    }

    /**
     * Null when the grid has no minimum for that level. The terms' modality may raise it; `$fullTime` stays the grid's.
     *
     * @param ?OvertimeBandsClause $overtime the agreement's hours, which say what part of a contract is structural overtime
     */
    public static function of(MinimumWageClause $clause, string $level, BigDecimal $monthlyHours, BigDecimal $smicHourly, ?WorkingTimeModality $modality = null, ?OvertimeBandsClause $overtime = null): ?self
    {
        if ($clause->isHourly()) {
            $rate = $clause->rateFor($level);
            if (null === $rate) {
                return null;
            }
            $structural = \in_array(MinimumWageClause::STRUCTURAL_OVERTIME, $clause->comparedWith, true) ? $overtime?->structuralHoursOf($monthlyHours) : null;

            return new self(
                $level,
                self::times($rate, $overtime?->legalMonthlyHours() ?? $monthlyHours),
                self::times($rate, $monthlyHours),
                $rate->toDecimal()->isLessThan($smicHourly),
                rate: $rate,
                hours: $monthlyHours,
                structuralHours: true === $structural?->isPositive() ? $structural : null,
                aboveSmic: $rate->toDecimal()->isGreaterThan($smicHourly),
            );
        }
        $fullTime = $clause->amountFor($level);
        if (null === $fullTime) {
            return null;
        }
        $percent = $modality?->percentFor($level);
        $raised = null === $percent ? $fullTime : Money::euros($fullTime->toDecimal()->multipliedBy($percent)->dividedBy(100, 2, RoundingMode::HalfUp));
        $hourly = $raised->toDecimal()->dividedBy($clause->monthlyReferenceHours(), 2, RoundingMode::HalfUp);

        return new self($level, $fullTime, self::prorated($clause, $raised, $monthlyHours), $hourly->isLessThan($smicHourly), $percent, null === $percent ? null : $modality->label);
    }

    /** « du niveau IC2.3 », followed by what raises it. */
    public function levelText(): string
    {
        return null === $this->raisedTo ? $this->level : \sprintf('%s porté à %s %% (%s)', $this->level, FrenchFormat::number($this->raisedTo), $this->modality);
    }

    /** « 1 872,00 € », or « 13,54 € × 169,00 h = 2 288,26 € » for an hourly rate. */
    public function amountText(): string
    {
        return null === $this->rate || null === $this->hours
            ? FrenchFormat::amountInEuros($this->amount)
            : \sprintf('%s × %s = %s', FrenchFormat::amountInEuros($this->rate), FrenchFormat::hours($this->hours), FrenchFormat::amountInEuros($this->amount));
    }

    /** A full-time minimum on the hours of a contract, to the cent. */
    public static function prorated(MinimumWageClause $clause, Money $fullTime, BigDecimal $monthlyHours): Money
    {
        return Money::euros($fullTime->toDecimal()->multipliedBy($monthlyHours)->dividedBy($clause->monthlyReferenceHours(), 2, RoundingMode::HalfUp));
    }

    public function isMetBy(Money $baseSalary): bool
    {
        return null === $this->rate || null === $this->hours
            ? $baseSalary->compareTo($this->amount) >= 0
            : $baseSalary->toDecimal()->dividedBy($this->hours->minus($this->structuralHours ?? 0), 2, RoundingMode::HalfUp)->isGreaterThanOrEqualTo($this->rate->toDecimal());
    }

    /** What is compared: the base salary, and the structural overtime at its rate when the contract has some. */
    public function counted(Money $baseSalary): Money
    {
        return null === $this->hours || null === $this->structuralHours
            ? $baseSalary
            : Money::euros($baseSalary->toDecimal()->multipliedBy($this->hours)->dividedBy($this->hours->minus($this->structuralHours), 2, RoundingMode::HalfUp));
    }

    private static function times(Money $rate, BigDecimal $hours): Money
    {
        return Money::euros($rate->toDecimal()->multipliedBy($hours), RoundingMode::HalfUp);
    }
}
