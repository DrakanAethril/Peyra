<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * An account over the exercise, for the annexe's table of provisions: what its à-nouveaux carried
 * (debit minus credit), then the debits and the credits of the other entries.
 */
final readonly class AccountMovement
{
    public function __construct(
        public string $number,
        public Money $opening,
        public Money $debit,
        public Money $credit,
    ) {
    }
}
