<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;

/**
 * A purchase invoice of a supplier established outside France, posted, as the e-reporting reads it (lot 6, step
 * 6.3h): its number and date read on the pièce, the supplier, the category proposed from the VAT reading of its
 * entry (LB for an intra-community acquisition of goods, PS for a service of a supplier not established, LBPS for
 * both; null when nothing reads) and its bases and VAT by rate - the reverse-charged VAT its entry reads, else
 * those read on the pièce.
 */
final readonly class EReportingPurchase
{
    /** @param list<VatLine> $vatLines */
    public function __construct(
        public ?int $id,
        public string $number,
        public \DateTimeImmutable $date,
        public string $supplierCode,
        public string $supplier,
        public string $country,
        public ?string $vatNumber,
        public ?string $proposedCategory,
        public array $vatLines,
    ) {
    }

    /** What a preparation's choice of category names it by: the supplier's code and the invoice's number, stable across a copy of the dossier. */
    public function key(): string
    {
        return $this->supplierCode.'|'.$this->number;
    }
}
