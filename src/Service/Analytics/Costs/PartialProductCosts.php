<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * One product's partial costs (lot 5, step 5.2b): its lines in the order a student draws them -
 * chiffre d'affaires, the elements of the variable cost, the variable cost, the marge sur coût
 * variable, its specific fixed charges and the marge sur coût spécifique - its rate of margin, and
 * what it sells at the threshold when the products keep their mix (null without a threshold).
 */
final readonly class PartialProductCosts
{
    /** @param list<CostLine> $lines */
    public function __construct(
        public PartialProduct $product,
        public array $lines,
        public Money $sales,
        public Money $variable,
        public Money $margin,
        public ?BigDecimal $rate,
        public Money $specificMargin,
        public ?BigDecimal $thresholdQuantity,
        public ?int $unitsToSell,
    ) {
    }
}
