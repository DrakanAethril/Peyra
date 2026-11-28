<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/** One period of a loan's amortisation table. */
final readonly class LoanRow
{
    public function __construct(
        public int $period,
        public Money $opening,
        public Money $interest,
        public Money $amortization,
        public Money $payment,
        public Money $closing,
    ) {
    }
}
