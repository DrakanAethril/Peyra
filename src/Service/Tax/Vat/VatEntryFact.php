<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * An entry of the period, read for the VAT return. `$transferRates`: for an entry that moves VAT on
 * receipts from 445800 to 445710 (a payment, step 2.6b), the rates (keys of `fiscal.vat.rates`) of the
 * invoices it settles - the base of what it makes due is read from them.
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
    ) {
    }
}
