<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/** A mass of the functional balance sheet with its lines (each its source) and its total. */
final readonly class FunctionalMassAmounts
{
    /** @param list<AnalysisLine> $lines */
    public function __construct(
        public FunctionalMass $mass,
        public array $lines,
        public Money $total,
    ) {
    }
}
