<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/** A leasing contract (crédit-bail): a rent a year, paid at the start of each year, and the purchase option paid at its end. */
final readonly class LeaseInput
{
    public function __construct(public Money $rent, public int $years, public Money $option)
    {
        if ($years < 1) {
            throw new \InvalidArgumentException('A lease lasts a year at least.');
        }
    }
}
