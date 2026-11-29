<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Service\Shared\Money;

/**
 * What the books say before a period or an exercise is closed (ClosingReadings gathers it, ClosingChecks
 * judges it). A control the scope does not run is null: a period checks neither the suspense accounts,
 * the lettering, the inventory nor the corporate tax; an exercise no payroll month.
 */
final readonly class ClosingFacts
{
    /**
     * @param array<int|string, Money>|null $suspense suspense accounts (471 to 475) not settled: number => balance (PHP makes the numbers integer keys)
     * @param list<string>|null         $vat       VAT periods not filed or not reconciled, in words; null: nothing to declare
     * @param list<string>|null         $bank      bank journals not reconciled up to the last day, in words; null: no bank journal moved
     * @param list<string>|null         $payroll   payroll months not closed or not posted, in words; null: no payslip
     * @param list<string>|null         $inventory inventory cycles still to pass, in words
     * @param list<string>              $refusals  what refuses the closing at every level, in words
     */
    public function __construct(
        public bool $exercise,
        public int $drafts,
        public ?array $suspense = null,
        public ?int $toLetter = null,
        public ?array $vat = null,
        public ?array $bank = null,
        public ?array $payroll = null,
        public ?array $inventory = null,
        public ?bool $corporateTax = null,
        public ?Money $debit = null,
        public ?Money $credit = null,
        public array $refusals = [],
    ) {
    }
}
