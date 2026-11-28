<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A material's supply hypotheses in a budget (lot 5, step 5.3): its purchase price, its stock when
 * the budget opens, its safety stock, the delivery delay in days, the cost of placing one order,
 * the yearly holding rate (percent of the average stock's value) and, when chosen, the quantity
 * ordered each time (null: the Wilson model's).
 */
final readonly class BudgetMaterial
{
    public function __construct(
        public string $code,
        public string $label,
        public string $unit,
        public Money $price,
        public BigDecimal $initialStock,
        public BigDecimal $safetyStock,
        public int $delay,
        public Money $orderCost,
        public BigDecimal $holdingRate,
        public ?BigDecimal $orderQuantity,
    ) {
    }
}
