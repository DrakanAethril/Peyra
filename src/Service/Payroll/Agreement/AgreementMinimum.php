<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\PaidBreakClause;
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
 *
 * An hourly rate with a paid break (2216, step 9E.2): the month the grid guarantees for the reference hours and their break,
 * prorated on the contract's hours, compared with the base salary and its own break - both unrounded, so that a small part-time
 * contract at the grid's rate is never a cent short.
 *
 * A forfait in days (2216, step 9E.5): the twelfth of the annual minimum of its days. The text compares the year's whole pay with it: a
 * base salary under the twelfth is said, the year's check (AgreementAnnualMinimum) decides.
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
        public ?BigDecimal $rate = null,
        public ?BigDecimal $hours = null,
        /** The structural overtime inside `$hours`; null without any. */
        public ?BigDecimal $structuralHours = null,
        /** An hourly rate over the SMIC's, not merely equal to it: an apprentice's share is then of the grid's. Always true for a monthly form, read on its amount. */
        public bool $aboveSmic = true,
        /** The paid break the salary is compared with, inside `$amount`; null: none. */
        public ?PaidBreakClause $break = null,
        /** The days a year of the forfait the amount is a twelfth for; null: a contract in hours. */
        public ?int $forfaitDays = null,
    ) {
    }

    /** The month of a forfait in days, null when the text has no minimum for it at that level. */
    public static function ofForfait(MinimumWageClause $clause, string $level, int $months, int $days): ?self
    {
        $annual = $clause->forfaitFor($level, $months, $days);
        if (null === $annual) {
            return null;
        }
        $twelfth = Money::euros($annual->dividedBy(12)->toScale(2, RoundingMode::HalfUp));

        return new self($level, $twelfth, $twelfth, false, forfaitDays: $days);
    }

    /**
     * Null when the grid has no minimum for that level. The terms' modality may raise it; `$fullTime` stays the grid's.
     *
     * @param ?OvertimeBandsClause $overtime the agreement's hours, which say what part of a contract is structural overtime
     * @param ?PaidBreakClause $break the agreement's paid break, for a grid that counts it
     */
    public static function of(MinimumWageClause $clause, string $level, BigDecimal $monthlyHours, BigDecimal $smicHourly, ?WorkingTimeModality $modality = null, ?OvertimeBandsClause $overtime = null, ?PaidBreakClause $break = null): ?self
    {
        if ($clause->isHourly()) {
            $rate = $clause->rateFor($level);
            if (null === $rate) {
                return null;
            }
            $guaranteed = $clause->amountFor($level);
            if (null !== $guaranteed && null !== $break) {
                return new self($level, self::times($rate, $clause->monthlyReferenceHours()), self::prorated($clause, $guaranteed, $monthlyHours), $rate->isLessThan($smicHourly), aboveSmic: $rate->isGreaterThan($smicHourly), break: $break);
            }
            $structural = \in_array(MinimumWageClause::STRUCTURAL_OVERTIME, $clause->comparedWith, true) ? $overtime?->structuralHoursOf($monthlyHours) : null;

            return new self(
                $level,
                self::times($rate, $overtime?->legalMonthlyHours() ?? $monthlyHours),
                self::times($rate, $monthlyHours),
                $rate->isLessThan($smicHourly),
                rate: $rate,
                hours: $monthlyHours,
                structuralHours: true === $structural?->isPositive() ? $structural : null,
                aboveSmic: $rate->isGreaterThan($smicHourly),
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
            : \sprintf('%s × %s = %s', FrenchFormat::quantity($this->rate, $this->rate->getScale()).FrenchFormat::NBSP.'€', FrenchFormat::hours($this->hours), FrenchFormat::amountInEuros($this->amount));
    }

    /** A full-time minimum on the hours of a contract, to the cent. */
    public static function prorated(MinimumWageClause $clause, Money $fullTime, BigDecimal $monthlyHours): Money
    {
        return Money::euros($fullTime->toDecimal()->multipliedBy($monthlyHours)->dividedBy($clause->monthlyReferenceHours(), 2, RoundingMode::HalfUp));
    }

    public function isMetBy(Money $baseSalary): bool
    {
        if (null !== $this->break) {
            return $baseSalary->toDecimal()->multipliedBy($this->break->rate->plus(1))->isGreaterThanOrEqualTo($this->amount->toDecimal());
        }

        return null === $this->rate || null === $this->hours
            ? $baseSalary->compareTo($this->amount) >= 0
            : $baseSalary->toDecimal()->dividedBy($this->hours->minus($this->structuralHours ?? 0), 2, RoundingMode::HalfUp)->isGreaterThanOrEqualTo($this->rate);
    }

    /** What is compared: the base salary, and the structural overtime at its rate when the contract has some, or the paid break. */
    public function counted(Money $baseSalary): Money
    {
        if (null !== $this->break) {
            return Money::euros($baseSalary->toDecimal()->multipliedBy($this->break->rate->plus(1)), RoundingMode::HalfUp);
        }

        return null === $this->hours || null === $this->structuralHours
            ? $baseSalary
            : Money::euros($baseSalary->toDecimal()->multipliedBy($this->hours)->dividedBy($this->hours->minus($this->structuralHours), 2, RoundingMode::HalfUp));
    }

    private static function times(BigDecimal $rate, BigDecimal $hours): Money
    {
        return Money::euros($rate->multipliedBy($hours), RoundingMode::HalfUp);
    }
}
