<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A product of a full-cost study (lot 5, step 5.2), its hypotheses: the quantities produced and
 * sold over the period, the sale price, its stock at the start of the period (step 2.5), the hours
 * of direct labour and the materials one unit takes, and the units of work of each principal
 * centre it consumes - per unit produced for supply and production, per unit sold for distribution.
 */
final readonly class CostProduct
{
    /**
     * @param list<CostMaterial>        $materials
     * @param array<string, BigDecimal> $units     by principal centre code
     */
    public function __construct(
        public string $code,
        public string $label,
        public BigDecimal $produced,
        public BigDecimal $sold,
        public Money $price,
        public BigDecimal $openingQuantity,
        public Money $openingValue,
        public BigDecimal $hours,
        public array $materials,
        public array $units,
        public string $openingSource = 'stock au début de la période',
    ) {
    }
}
