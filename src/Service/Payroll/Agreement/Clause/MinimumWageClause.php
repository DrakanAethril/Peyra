<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** `minimum_wage`, form `monthly_amount` (3222): a monthly minimum per level, for the reference hours, compared with the elements named. */
final readonly class MinimumWageClause
{
    /**
     * @param list<string>         $comparedWith « base_salary »…
     * @param array<string, Money> $amounts      by level code
     */
    public function __construct(
        public string $form,
        public BigDecimal $referenceHours,
        public array $comparedWith,
        public array $amounts,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(
            ClauseValue::text($fields['form']),
            ClauseValue::decimal($fields['reference_hours']),
            ClauseValue::texts($fields['compared_with']),
            array_map(ClauseValue::money(...), ClauseValue::map($fields['amounts'])),
        );
    }

    public function amountFor(string $level): ?Money
    {
        return $this->amounts[$level] ?? null;
    }
}
