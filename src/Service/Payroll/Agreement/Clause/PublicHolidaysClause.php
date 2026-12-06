<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/** `public_holidays` (3222): the premium of a public holiday worked, when it applies, and whether it adds to overtime. */
final readonly class PublicHolidaysClause
{
    /**
     * @param BigDecimal   $workedPremiumRate a fraction: 1 for 100 %
     * @param list<string> $appliesTo
     */
    public function __construct(
        public BigDecimal $workedPremiumRate,
        public array $appliesTo,
        public bool $cumulativeWithOvertime,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(ClauseValue::rate($fields['worked_premium_rate']), ClauseValue::texts($fields['applies_to']), ClauseValue::boolean($fields['cumulative_with_overtime']));
    }
}
