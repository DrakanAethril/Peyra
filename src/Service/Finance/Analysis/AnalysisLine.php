<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * A line of a financial analysis table: its label, its amount and how it is obtained (`formula`: the
 * posts and accounts of the financial statements it reads, or the lines it adds). `cell`: the id a
 * student fills at « Aucun filet », null when the line is not to fill.
 */
final readonly class AnalysisLine
{
    public function __construct(
        public string $label,
        public Money $amount,
        public string $formula,
        public ?string $cell = null,
    ) {
    }
}
