<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A product of a budget (lot 5, step 5.3): its article, its sale price (HT), its stock when the
 * budget opens, by month the quantity sold and the stock wanted at the month's end, and its
 * materials per unit produced (its nomenclature, `code` and `quantity`).
 */
final readonly class BudgetProduct
{
    /**
     * @param list<BigDecimal>                                $sales       one per month of the budget
     * @param list<BigDecimal>                                $finalStocks one per month of the budget
     * @param list<array{code: string, quantity: BigDecimal}> $materials
     */
    public function __construct(
        public string $code,
        public string $label,
        public string $unit,
        public Money $price,
        public BigDecimal $initialStock,
        public array $sales,
        public array $finalStocks,
        public array $materials,
    ) {
    }
}
