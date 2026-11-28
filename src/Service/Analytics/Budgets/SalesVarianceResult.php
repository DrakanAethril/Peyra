<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The variances on turnover and margin calculated (lot 5, step 5.3). `turnover` and `margin` hold
 * `budget`, `actual`, `average` (the budget's average price or unit margin), `global`, `unit` (the
 * variance on price, or on unit margin), `volume`, `quantity` and `composition`.
 */
final readonly class SalesVarianceResult
{
    /**
     * @param list<SalesVarianceProduct>                                                                                                  $products
     * @param array{budget: Money, actual: Money, average: ?Money, global: Money, unit: Money, volume: Money, quantity: Money, composition: Money} $turnover
     * @param array{budget: Money, actual: Money, average: ?Money, global: Money, unit: Money, volume: Money, quantity: Money, composition: Money} $margin
     */
    public function __construct(
        public array $products,
        public BigDecimal $budgetQuantity,
        public BigDecimal $actualQuantity,
        public array $turnover,
        public array $margin,
    ) {
    }

    /** @return array<string, Money> every figure a student finds, by cell id */
    public function cells(): array
    {
        $cells = [];
        foreach (['turnover', 'margin'] as $table) {
            foreach (['global', 'unit', 'volume', 'quantity', 'composition'] as $part) {
                $cells['variance.'.$table.'.'.$part] = $this->{$table}[$part];
            }
        }

        return $cells;
    }
}
