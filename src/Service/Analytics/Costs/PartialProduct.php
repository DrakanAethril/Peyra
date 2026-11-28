<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A product of a partial-cost study (lot 5, step 5.2b): the units sold over the period and their
 * price, the elements of its variable cost per unit, and the fixed charges that are its own (the
 * study's hypothesis, taken out of the fixed charges of the period).
 */
final readonly class PartialProduct
{
    /** @param list<VariableElement> $elements */
    public function __construct(
        public string $code,
        public string $label,
        public BigDecimal $sold,
        public Money $price,
        public array $elements,
        public Money $specific,
    ) {
    }
}
