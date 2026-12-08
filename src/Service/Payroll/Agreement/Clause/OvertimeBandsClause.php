<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/** `overtime_bands`, `bands: legal` (3222): the collective weekly hours and the floor of the Code du travail's premiums. */
final readonly class OvertimeBandsClause
{
    /** @param BigDecimal $minimumRate a fraction: 0.25 for 25 % */
    public function __construct(
        public BigDecimal $collectiveWeeklyHours,
        public string $bands,
        public BigDecimal $minimumRate,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(ClauseValue::decimal($fields['collective_weekly_hours']), ClauseValue::text($fields['bands']), ClauseValue::rate($fields['minimum_rate']));
    }
}
