<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A product's lines of the budgets of sales and production (lot 5, step 5.3), month by month: the
 * sales in value (quantity × price, to the cent), the stock at the month's start (the previous
 * month's end), the stock wanted at its end, and the production: sales + final stock − initial stock.
 */
final readonly class ProductPlan
{
    /**
     * @param list<Money>      $amounts
     * @param list<BigDecimal> $openings
     * @param list<BigDecimal> $production
     */
    public function __construct(
        public BudgetProduct $product,
        public array $amounts,
        public array $openings,
        public array $production,
    ) {
    }

    public function salesTotal(): Money
    {
        return Money::sum($this->amounts);
    }

    public function quantityTotal(): BigDecimal
    {
        return BigDecimal::sum(BigDecimal::zero(), ...$this->product->sales);
    }

    public function productionTotal(): BigDecimal
    {
        return BigDecimal::sum(BigDecimal::zero(), ...$this->production);
    }
}
