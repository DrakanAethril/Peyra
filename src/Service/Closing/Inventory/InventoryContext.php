<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Accounting\Entry\GridLine;
use App\Service\Shared\Money;

/**
 * What an inventory cycle's assistant reads besides its hypotheses (step 3.5), gathered by
 * InventoryWorks so that the assistants stay pure: the exercise's first and last days, the dossier's
 * plan (an account of the plan comptable at the nearest number the plan holds), what each account
 * opened the exercise on (its à-nouveaux, debit − credit, by number), what the stock accounts hold before the stocks' own entry
 * (a hotel counts its food each month: its variation starts from the last count, not from the opening), the third parties by code, the
 * VAT rates of the millésime (percent texts, the normal rate first), the value of the état du stock
 * at the last day (null when no article is followed), and for the reversals the lines of the previous
 * exercise's entries to reverse, with their pièce.
 */
final readonly class InventoryContext
{
    /**
     * @param \Closure(string): string                 $accountOf    the plan's account at the nearest number
     * @param array<array-key, Money>                  $opening      by account number
     * @param \Closure(string): ?InventoryParty        $thirdPartyOf by code (or auxiliary code)
     * @param list<string>                             $vatRates
     * @param list<array{document: string, line: GridLine}> $previousLines
     * @param array<array-key, Money>                  $stocks       by stock account number, for the stocks alone
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public \Closure $accountOf,
        public array $opening = [],
        public ?\Closure $thirdPartyOf = null,
        public array $vatRates = [],
        public ?Money $stockValue = null,
        public array $previousLines = [],
        public array $stocks = [],
    ) {
    }

    public function account(string $number): string
    {
        return ($this->accountOf)($number);
    }

    /** What the account opened the exercise on, debit − credit. */
    public function opening(string $number): Money
    {
        return $this->opening[$number] ?? Money::zero();
    }

    /** What a stock account holds before the stocks' entry, debit − credit: its opening when nothing moved it since. */
    public function stock(string $number): Money
    {
        return $this->stocks[$number] ?? $this->opening($number);
    }

    public function party(string $code): ?InventoryParty
    {
        return '' === $code || null === $this->thirdPartyOf ? null : ($this->thirdPartyOf)($code);
    }
}
