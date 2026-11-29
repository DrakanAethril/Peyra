<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

/**
 * What a 2058 line reads in the books (TaxFormLine::$books): the amount in cents, the same rounded to
 * the euro, and where it comes from - each account with its amount, or the income statement's result.
 */
final readonly class TaxBookReading
{
    /** @param list<array{account: string, label: string, cents: int}> $accounts */
    public function __construct(
        public int $cents,
        public array $accounts,
        public bool $fromResult = false,
    ) {
    }

    public function euros(): int
    {
        return CorporateTaxRounding::euros($this->cents);
    }
}
