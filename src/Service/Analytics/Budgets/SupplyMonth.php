<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** A month of a material's supply budget (lot 5, step 5.3): opening stock, deliveries, consumption, closing stock, purchases in value. */
final readonly class SupplyMonth
{
    public function __construct(
        public BigDecimal $opening,
        public int $deliveries,
        public BigDecimal $delivered,
        public BigDecimal $consumed,
        public BigDecimal $closing,
        public Money $purchases,
    ) {
    }
}
