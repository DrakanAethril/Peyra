<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Enum\Document\DocumentType;
use App\Service\Accounting\Template\VatRate;
use App\Service\EInvoicing\Cii\CiiAllowanceCharge;
use App\Service\EInvoicing\Cii\CiiInvoice;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\Shared\Money;

/**
 * The read data of a pièce that is a Factur-X (step 6.3f, pure): what its XML says, read by
 * CiiInvoiceReader - exact by construction, never typed. A 381 is a credit note, anything else a
 * purchase invoice; the VAT lines are the breakdown's, the totals BT-109, BT-110 and BT-112; the
 * seller's name, SIREN and VAT number find its third party (Documents); the document's charges (BG-21)
 * are proposed on a line of their own (PieceProcessing).
 */
final readonly class EInvoiceReading
{
    /**
     * @param list<VatLine>            $vatLines
     * @param list<CiiAllowanceCharge> $charges
     */
    private function __construct(
        public CiiInvoice $invoice,
        public DocumentType $type,
        public array $vatLines,
        public array $charges,
    ) {
    }

    public static function of(string $xml): self
    {
        $invoice = CiiInvoiceReader::read($xml);
        $vatLines = [];
        foreach ($invoice->vatBreakdown as $line) {
            $vatLines[] = new VatLine(null === $line->rate ? '0' : VatRate::canonical($line->rate), $line->base, $line->vat);
        }

        return new self(
            $invoice,
            '381' === $invoice->typeCode ? DocumentType::CreditNote : DocumentType::PurchaseInvoice,
            $vatLines,
            array_values(array_filter($invoice->allowancesCharges, static fn (CiiAllowanceCharge $charge): bool => $charge->charge)),
        );
    }

    /** The document's charges summed by VAT rate (« 20 » → 85,00). @return array<string, Money> */
    public function chargesByRate(): array
    {
        $sums = [];
        foreach ($this->charges as $charge) {
            $rate = null === $charge->rate ? '0' : VatRate::canonical($charge->rate);
            $sums[$rate] = ($sums[$rate] ?? Money::zero())->plus($charge->amount);
        }

        return $sums;
    }
}
