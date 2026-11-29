<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use Brick\Math\BigDecimal;

/** A delivery of the supply budget (lot 5, step 5.3): when it is ordered, when it arrives, how much, and the stock it finds. */
final readonly class Delivery
{
    public function __construct(
        public \DateTimeImmutable $orderedOn,
        public \DateTimeImmutable $deliveredOn,
        public BigDecimal $quantity,
        public BigDecimal $stockBefore,
    ) {
    }
}
