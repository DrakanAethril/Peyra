<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A product of the variances on sales and margin (lot 5, step 5.3): what the budget planned (its
 * quantity at its price), what was sold (a quantity, a turnover), and its standard unit cost - the
 * margin is read at it, so that the cost variances stay apart.
 */
final readonly class SalesVarianceProduct
{
    public function __construct(
        public string $code,
        public string $label,
        public BigDecimal $budgetQuantity,
        public Money $budgetPrice,
        public BigDecimal $actualQuantity,
        public Money $actualRevenue,
        public Money $standardCost,
    ) {
    }

    public function budgetRevenue(): Money
    {
        return BudgetRounding::times($this->budgetQuantity, $this->budgetPrice);
    }

    /** The quantity sold at the budget's price. */
    public function actualAtBudgetPrice(): Money
    {
        return BudgetRounding::times($this->actualQuantity, $this->budgetPrice);
    }

    public function priceVariance(): Money
    {
        return $this->actualRevenue->minus($this->actualAtBudgetPrice());
    }

    public function budgetUnitMargin(): Money
    {
        return $this->budgetPrice->minus($this->standardCost);
    }

    public function budgetMargin(): Money
    {
        return BudgetRounding::times($this->budgetQuantity, $this->budgetUnitMargin());
    }

    /** The quantity sold at the budget's unit margin. */
    public function actualAtBudgetMargin(): Money
    {
        return BudgetRounding::times($this->actualQuantity, $this->budgetUnitMargin());
    }

    /** The turnover less the quantity sold at the standard cost. */
    public function actualMargin(): Money
    {
        return $this->actualRevenue->minus(BudgetRounding::times($this->actualQuantity, $this->standardCost));
    }
}
