<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The variances of an element of cost (lot 5, step 5.3), a positive variance being unfavourable: a
 * direct charge splits into quantity and price, a centre into budget, activity and yield (`price`
 * holds the budget variance, `quantity` the yield, `activity` null for a direct charge).
 */
final readonly class CostVarianceRow
{
    public function __construct(
        public CostElement $element,
        public BigDecimal $standardQuantity,
        public Money $standardCost,
        public Money $atStandardPrice,
        public ?Money $flexibleBudget,
        public Money $global,
        public Money $quantity,
        public Money $price,
        public ?Money $activity,
    ) {
    }
}
