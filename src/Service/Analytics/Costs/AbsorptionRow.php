<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What a principal centre passed to the products studied (lot 5, step 5.2): its total after the
 * secondary distribution, the units of work the products consumed, the amount imputed, and what is
 * left in the centre - the products not studied, and the cents of rounding.
 */
final readonly class AbsorptionRow
{
    public function __construct(
        public CostCentre $centre,
        public Money $total,
        public BigDecimal $units,
        public Money $imputed,
        public Money $left,
    ) {
    }
}
