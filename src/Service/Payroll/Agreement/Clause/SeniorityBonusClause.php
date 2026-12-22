<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * `seniority_bonus`, for the reference hours: form `grid_by_level` (3222), a monthly amount per level and per threshold
 * of years; form `point_multiple` (787), so many times the point (the minimum's base value on the pay day) a year, the same
 * for every level, paid by twelfths (step 9B.3).
 */
final readonly class SeniorityBonusClause
{
    public const string POINT_MULTIPLE = 'point_multiple';
    public const string ENTITLEMENT = 'entitlement';

    /**
     * @param list<int>                  $thresholdsYears increasing
     * @param array<string, list<Money>> $amounts         by level code, one per threshold; a level absent has no bonus; empty for `point_multiple`
     * @param list<int>                  $multiples       of the point, one per threshold; empty for `grid_by_level`
     * @param list<string>               $keptDuring      the absences that do not reduce it
     */
    public function __construct(
        public string $form,
        public array $thresholdsYears,
        public BigDecimal $referenceHours,
        public string $partTime,
        public string $mode,
        public array $amounts,
        public array $multiples = [],
        public array $keptDuring = [],
    ) {
    }

    public function isPointMultiple(): bool
    {
        return self::POINT_MULTIPLE === $this->form;
    }

    /** The working days (« jours ouvrables ») of unpaid absence in a month that do not reduce it (787, art. 5.1.2), zero when the clause names none. */
    public function unpaidDaysKept(): int
    {
        return \in_array('unpaid_absence_up_to_6_working_days', $this->keptDuring, true) ? 6 : 0;
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(
            ClauseValue::text($fields['form']),
            array_map(ClauseValue::integer(...), ClauseValue::list($fields['thresholds_years'])),
            ClauseValue::decimal($fields['reference_hours']),
            ClauseValue::text($fields['part_time']),
            ClauseValue::text($fields['mode']),
            array_map(static fn (mixed $row): array => array_map(ClauseValue::money(...), ClauseValue::list($row)), ClauseValue::map($fields['amounts'] ?? [])),
            array_map(ClauseValue::integer(...), ClauseValue::list($fields['multiples'] ?? [])),
            ClauseValue::texts($fields['kept_during'] ?? []),
        );
    }
}
