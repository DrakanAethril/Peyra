<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The CA3 worked out from the books: every line's amounts in whole euros and the items each one is
 * made of (« chaque case sait d'où vient son montant »).
 */
final readonly class Ca3Computation
{
    /**
     * @param array<string, Ca3Value>      $values
     * @param array<string, list<VatItem>> $sources line => items
     */
    public function __construct(public array $values, public array $sources)
    {
    }

    public function value(string $line): Ca3Value
    {
        return $this->values[$line] ?? new Ca3Value();
    }

    /** @return list<VatItem> */
    public function sourcesOf(string $line): array
    {
        return $this->sources[$line] ?? [];
    }
}
