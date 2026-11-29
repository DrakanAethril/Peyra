<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * One element of a product's variable cost (lot 5, step 5.2b): what one unit takes of it - a
 * material, hours of direct labour, units of work of a centre - and its cost, with where the cost
 * comes from. Its amount is the quantity per unit × the units sold × the cost (CostRounding::times).
 */
final readonly class VariableElement
{
    public function __construct(
        public string $key,
        public string $label,
        public BigDecimal $perUnit,
        public Money $unitCost,
        public string $source,
    ) {
    }
}
