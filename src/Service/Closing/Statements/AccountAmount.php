<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/** An account of the trial balance the statements are drawn from: its number, its label, its balance (debit minus credit). */
final readonly class AccountAmount
{
    public function __construct(
        public string $number,
        public string $label,
        public Money $balance,
    ) {
    }
}
