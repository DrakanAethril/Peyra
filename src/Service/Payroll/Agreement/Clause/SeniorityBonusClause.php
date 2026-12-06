<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** `seniority_bonus`, form `grid_by_level` (3222): a monthly amount per level and per threshold of years, for the reference hours. */
final readonly class SeniorityBonusClause
{
    /**
     * @param list<int>                  $thresholdsYears increasing
     * @param array<string, list<Money>> $amounts         by level code, one per threshold; a level absent has no bonus
     */
    public function __construct(
        public string $form,
        public array $thresholdsYears,
        public BigDecimal $referenceHours,
        public string $partTime,
        public string $mode,
        public array $amounts,
    ) {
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
            array_map(static fn (mixed $row): array => array_map(ClauseValue::money(...), ClauseValue::list($row)), ClauseValue::map($fields['amounts'])),
        );
    }
}
