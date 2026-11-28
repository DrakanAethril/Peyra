<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * An entry the VAT reading sets apart (design-ux.md § 4.6, « écritures sans code de TVA listées à part »):
 * its collected VAT, in cents, is not declared until the entry is corrected, and the reason says why.
 */
final readonly class VatApart
{
    public function __construct(
        public int $entryId,
        public string $document,
        public \DateTimeImmutable $date,
        public string $label,
        public string $reason,
        public int $tax,
    ) {
    }
}
