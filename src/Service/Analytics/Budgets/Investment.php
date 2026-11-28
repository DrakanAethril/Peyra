<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/**
 * An investment of the budget (lot 5, step 5.3): acquired and paid in a month of the budget (`month`,
 * 0 for the first), its cost excluding VAT, depreciated straight-line over `years` from the month
 * it is acquired.
 */
final readonly class Investment
{
    public function __construct(
        public string $label,
        public int $month,
        public Money $amount,
        public int $years,
    ) {
    }
}
