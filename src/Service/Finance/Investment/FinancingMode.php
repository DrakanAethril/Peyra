<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/** A way of financing the investment and its discounted net outflows: its cost. */
final readonly class FinancingMode
{
    /** @param list<FinancingDate> $dates */
    public function __construct(public string $key, public string $label, public string $rule, public array $dates)
    {
    }

    public function cost(): Money
    {
        return Money::sum(array_map(static fn (FinancingDate $date): Money => $date->discounted, $this->dates));
    }
}
