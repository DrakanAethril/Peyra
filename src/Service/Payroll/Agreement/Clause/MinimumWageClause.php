<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Payroll\Agreement\AgreementLevel;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * `minimum_wage`: a minimum per level, for the reference hours, compared with the elements named.
 *
 * - `monthly_amount` (3222): the monthly amounts themselves;
 * - `annual_points` (787, art. 5.1.1.1): an annual minimum - the first `base_points` points of the coefficient at the base
 *   value, the others at the hierarchical value; a level without coefficient (the members of the Ordre, indice 40) has
 *   its own annual amount. The monthly amount is its twelfth, to the cent (`monthly_check: annual_divided_by_12`);
 * - `hourly_rate` (1979): an hour's, for the hours of the contract whatever they are - so without reference hours nor a
 *   monthly amount; `structural_overtime` among the elements compared counts the hours a collective time above the legal one
 *   makes every week, at the base rate (AgreementMinimum);
 * - `hourly_rate` with a paid break (2216, step 9E.2): the rates, and the monthly amounts the grid guarantees for the reference hours
 *   and their break, to compare with a pay in hours; the annual ones are shown; those of a forfait in days, by months in the
 *   level, are for the contracts counted so (step 9E.5).
 */
final readonly class MinimumWageClause
{
    public const string ANNUAL_POINTS = 'annual_points';
    public const string HOURLY_RATE = 'hourly_rate';
    public const string STRUCTURAL_OVERTIME = 'structural_overtime';
    public const string PAID_BREAK = 'paid_break';

    /**
     * @param list<string>            $comparedWith « base_salary »…
     * @param array<array-key, Money> $amounts      a month's, by level code
     * @param array<array-key, Money> $annual       a year's, by level code; empty for a monthly form
     * @param array<array-key, BigDecimal> $rates   an hour's, by level code; empty but for `hourly_rate`
     * @param array<array-key, list<array{fromMonths: int, amount: Money}>> $forfaitAnnual a year's of a forfait in days, by level code and months in it
     */
    public function __construct(
        public string $form,
        /** Null for an `hourly_rate` without a paid break. */
        public ?BigDecimal $referenceHours,
        public array $comparedWith,
        public array $amounts,
        public array $annual = [],
        public ?int $basePoints = null,
        public ?Money $baseValue = null,
        public ?Money $hierarchicalValue = null,
        public array $rates = [],
        /** The paid break of the reference hours, inside the amounts; null: the text has none. */
        public ?BigDecimal $breakHours = null,
        public ?int $forfaitDays = null,
        public array $forfaitAnnual = [],
    ) {
    }

    /** @param list<AgreementLevel> $levels the convention's grid, whose coefficients make the annual minima */
    public static function read(mixed $value, array $levels = []): self
    {
        $fields = ClauseValue::map($value);
        $form = ClauseValue::text($fields['form']);
        $comparedWith = ClauseValue::texts($fields['compared_with']);
        if (isset($fields['paid_break_hours'])) {
            $forfait = isset($fields['forfait_days_annual_minimum']) ? ClauseValue::map($fields['forfait_days_annual_minimum']) : null;
            $amounts = static fn (string $field): array => array_map(ClauseValue::money(...), ClauseValue::map($fields[$field] ?? []));

            return new self($form, ClauseValue::decimal($fields['reference_hours']), $comparedWith, $amounts('monthly_guaranteed'), $amounts('annual_guaranteed'),
                rates: array_map(self::rate(...), ClauseValue::map($fields['rates'])),
                breakHours: ClauseValue::decimal($fields['paid_break_hours']),
                forfaitDays: null === $forfait ? null : ClauseValue::integer($forfait['days']),
                forfaitAnnual: null === $forfait ? [] : array_map(static fn (mixed $steps): array => array_map(static function (mixed $step): array {
                    $step = ClauseValue::map($step);

                    return ['fromMonths' => ClauseValue::integer($step['from_months']), 'amount' => ClauseValue::money($step['amount'])];
                }, ClauseValue::list($steps)), ClauseValue::map($forfait['amounts'])));
        }
        if (self::HOURLY_RATE === $form) {
            return new self($form, null, $comparedWith, [], rates: array_map(self::rate(...), ClauseValue::map($fields['rates'])));
        }
        $hours = ClauseValue::decimal($fields['reference_hours']);
        if (self::ANNUAL_POINTS !== $form) {
            return new self($form, $hours, $comparedWith, array_map(ClauseValue::money(...), ClauseValue::map($fields['amounts'])));
        }

        $points = ClauseValue::integer($fields['base_points']);
        $base = ClauseValue::money($fields['base_value']);
        $hierarchical = ClauseValue::money($fields['hierarchical_value']);
        $annual = array_map(ClauseValue::money(...), ClauseValue::map($fields['member_annual_minimum'] ?? []));
        foreach ($levels as $level) {
            if (null !== $level->coefficient) {
                $annual[$level->code] = Money::cents($base->cents * min($points, $level->coefficient) + $hierarchical->cents * max(0, $level->coefficient - $points));
            }
        }

        return new self($form, $hours, $comparedWith, array_map(static fn (Money $year): Money => Money::euros($year->toDecimal()->dividedBy(12, 2, RoundingMode::HalfUp)), $annual), $annual, $points, $base, $hierarchical);
    }

    /** The annual minimum of a forfait in days at that level after so many months in it, on the days of the contract; null: the text has none. */
    public function forfaitFor(string $level, int $months, int $days): ?BigRational
    {
        $amount = null;
        foreach ($this->forfaitAnnual[$level] ?? [] as $step) {
            $amount = $months >= $step['fromMonths'] ? $step['amount'] : $amount;
        }

        return null === $amount || null === $this->forfaitDays ? null : BigRational::of($amount->toDecimal())->multipliedBy($days)->dividedBy($this->forfaitDays);
    }

    public function isAnnual(): bool
    {
        return self::ANNUAL_POINTS === $this->form;
    }

    /** The hours of the month the amounts are for. */
    public function monthlyReferenceHours(): BigDecimal
    {
        return $this->referenceHours ?? throw new \LogicException('An hourly minimum has no reference hours.');
    }

    public function isHourly(): bool
    {
        return self::HOURLY_RATE === $this->form;
    }

    /** The level's minimum for one hour, to the cent or to the thousandth as the text writes it (2216: 13.608), null for another form. */
    public function rateFor(string $level): ?BigDecimal
    {
        return $this->rates[$level] ?? null;
    }

    private static function rate(mixed $node): BigDecimal
    {
        $rate = ClauseValue::decimal($node);

        return $rate->toScale(max(2, $rate->getScale()));
    }

    /** The level's monthly minimum for the reference hours: the twelfth of an annual one; null for an hourly form. */
    public function amountFor(string $level): ?Money
    {
        return $this->amounts[$level] ?? null;
    }

    /** The level's annual minimum for the reference hours, null for a monthly form. */
    public function annualFor(string $level): ?Money
    {
        return $this->annual[$level] ?? null;
    }
}
