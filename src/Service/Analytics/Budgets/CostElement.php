<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * An element of a product's standard cost (lot 5, step 5.3): a direct charge (a material, hours of
 * labour) - its standard quantity per unit produced at its standard price - or a centre - its units
 * of work per unit produced at the standard cost of a unit, of which `fixed` the budgeted fixed
 * charges at the `normal` activity. Then what was actually consumed and what it cost.
 */
final readonly class CostElement
{
    public function __construct(
        public string $label,
        public bool $centre,
        public BigDecimal $standardQuantity,
        public Money $standardPrice,
        public BigDecimal $actualQuantity,
        public Money $actualCost,
        public Money $fixed,
        public BigDecimal $normal,
    ) {
    }
}
