<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;

/** A line of the analytic balance: an account of a section (or an analytic operation), its charges and products. */
final readonly class AnalyticBalanceLine
{
    public function __construct(
        public ?string $account,
        public string $label,
        public Money $charges,
        public Money $products,
    ) {
    }

    public function result(): Money
    {
        return $this->products->minus($this->charges);
    }
}
