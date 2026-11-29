<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** A line of the N / N-1 comparison (step 5.4b): both amounts, the change and its rate on N-1. */
final readonly class ComparisonLine
{
    public function __construct(
        public string $label,
        public Money $now,
        public Money $before,
    ) {
    }

    public function change(): Money
    {
        return $this->now->minus($this->before);
    }

    /** The change as a percentage of N-1 (its absolute value), null when N-1 is zero. */
    public function rate(): ?BigDecimal
    {
        return AnalysisRounding::ratio($this->change(), $this->before->abs(), 100);
    }
}
