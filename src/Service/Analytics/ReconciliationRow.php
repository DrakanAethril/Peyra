<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;

/** A line of the reconciliation: its letter, what it is, the amount, how it is computed or where it is read. */
final readonly class ReconciliationRow
{
    public function __construct(
        public string $letter,
        public string $label,
        public Money $amount,
        /** « A − B + C + D », or where the amount is read (« comptes 6, débit − crédit »). */
        public string $source,
        public bool $total = false,
    ) {
    }
}
