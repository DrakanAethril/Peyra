<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A component of a product's bill of materials in a full-cost study (lot 5, step 5.2): the
 * quantity one unit produced consumes, and the unit cost it is valued at with where that cost
 * comes from (the stock's valuation at the end of the period, step 2.5, else the article's price).
 */
final readonly class CostMaterial
{
    public function __construct(
        public string $code,
        public string $label,
        public BigDecimal $perUnit,
        public Money $unitCost,
        public string $source,
    ) {
    }
}
