<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;

/**
 * A row of the table of distribution of indirect charges (lot 5, step 5.2): its label, what it
 * comes from or how it is calculated, the amount of each centre (null: none) and the row's total.
 * `kind`: `charge` (primary distribution), `subtotal`, `given` (an auxiliary centre distributed),
 * `total` (after the secondary distribution).
 */
final readonly class DistributionRow
{
    /** @param array<string, Money|null> $amounts by centre code */
    public function __construct(
        public string $label,
        public string $source,
        public array $amounts,
        public Money $total,
        public string $kind,
    ) {
    }
}
