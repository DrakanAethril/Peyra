<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * An entry of the period, read for the VAT return. `$transferRates`: for an entry that moves VAT on
 * receipts from 445800 to 445710 (a payment, step 2.6b), the rates (keys of `fiscal.vat.rates`) of the
 * invoices it settles - the base of what it makes due is read from them. `$leftWaitingBase` and
 * `$leftWaitingTax`, in cents: what a receipt should have made due and left on 445800 (VatLeftWaiting), negative when it
 * moved more than its invoice's. `$doubt`: what the books alone cannot settle about it (VatDoubt).
 */
final readonly class VatEntryFact
{
    /**
     * @param list<VatLineFact> $lines
     * @param list<string>      $transferRates
     */
    public function __construct(
        public int $entryId,
        public string $journal,
        public \DateTimeImmutable $date,
        public string $document,
        public string $label,
        public array $lines,
        public bool $validated = true,
        public array $transferRates = [],
        /** The dossier's date it was validated on; null in the brouillard. */
        public ?\DateTimeImmutable $validatedOn = null,
        public int $leftWaitingBase = 0,
        public int $leftWaitingTax = 0,
        public ?VatDoubt $doubt = null,
    ) {
    }

    /** Whether a line is on an account of this root. */
    public function touches(string $root): bool
    {
        return array_any($this->lines, static fn (VatLineFact $line): bool => str_starts_with($line->account, $root));
    }

    /** Credits less debits on the accounts of this root, in cents. */
    public function credited(string $root): int
    {
        return array_sum(array_map(static fn (VatLineFact $line): int => str_starts_with($line->account, $root) ? $line->credit - $line->debit : 0, $this->lines));
    }
}
