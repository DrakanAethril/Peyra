<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The Wilson model of a material (lot 5, step 5.3): the yearly consumption D, the economic quantity
 * Q* = √(2 D Cl ÷ (p t)), the number of orders N = D ÷ Q*, the period between two orders in days of
 * a 360-day year, and the yearly costs of ordering (N × Cl) and of holding (Q* ÷ 2 × p × t) at Q*.
 */
final readonly class WilsonResult
{
    public function __construct(
        public BigRational $yearly,
        public BigDecimal $quantity,
        public BigDecimal $orders,
        public BigDecimal $period,
        public Money $orderingCost,
        public Money $holdingCost,
    ) {
    }

    public function totalCost(): Money
    {
        return $this->orderingCost->plus($this->holdingCost);
    }
}
