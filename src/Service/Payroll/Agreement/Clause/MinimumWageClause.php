<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Payroll\Agreement\AgreementLevel;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * `minimum_wage`: a minimum per level, for the reference hours, compared with the elements named.
 *
 * - `monthly_amount` (3222): the monthly amounts themselves;
 * - `annual_points` (787, art. 5.1.1.1): an annual minimum - the first `base_points` points of the coefficient at the base
 *   value, the others at the hierarchical value; a level without coefficient (the members of the Ordre, indice 40) has
 *   its own annual amount. The monthly amount is its twelfth, to the cent (`monthly_check: annual_divided_by_12`).
 */
final readonly class MinimumWageClause
{
    public const string ANNUAL_POINTS = 'annual_points';

    /**
     * @param list<string>            $comparedWith « base_salary »…
     * @param array<array-key, Money> $amounts      a month's, by level code
     * @param array<array-key, Money> $annual       a year's, by level code; empty for a monthly form
     */
    public function __construct(
        public string $form,
        public BigDecimal $referenceHours,
        public array $comparedWith,
        public array $amounts,
        public array $annual = [],
        public ?int $basePoints = null,
        public ?Money $baseValue = null,
        public ?Money $hierarchicalValue = null,
    ) {
    }

    /** @param list<AgreementLevel> $levels the convention's grid, whose coefficients make the annual minima */
    public static function read(mixed $value, array $levels = []): self
    {
        $fields = ClauseValue::map($value);
        $form = ClauseValue::text($fields['form']);
        $hours = ClauseValue::decimal($fields['reference_hours']);
        $comparedWith = ClauseValue::texts($fields['compared_with']);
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

    public function isAnnual(): bool
    {
        return self::ANNUAL_POINTS === $this->form;
    }

    /** The level's monthly minimum for the reference hours: the twelfth of an annual one. */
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
