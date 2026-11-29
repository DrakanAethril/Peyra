<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/** What the entries of a period bring to the VAT return: the items declared, the entries set apart, the drafts left. */
final readonly class VatReading
{
    /**
     * @param list<VatItem>      $items
     * @param list<VatApart>     $apart
     * @param list<VatEntryFact> $drafts the period's entries still in the brouillard, read nowhere else
     */
    public function __construct(public array $items, public array $apart, public array $drafts)
    {
    }

    /** @return list<VatItem> */
    public function itemsOf(VatOperation $operation): array
    {
        return array_values(array_filter($this->items, static fn (VatItem $item): bool => $item->operation === $operation));
    }
}
