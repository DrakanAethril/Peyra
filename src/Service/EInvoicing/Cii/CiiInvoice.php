<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/**
 * An invoice as the CII XML of the norm EN 16931 carries it (lot 6, step 6.3b), on primitives and
 * independent of the entities: what CiiInvoiceFromSales makes of a validated sales document, what
 * CiiInvoiceWriter writes and what CiiInvoiceReader reads back. Amounts are Money, quantities and
 * rates exact decimals. A text left empty is a missing datum (a read XML may lack one): CiiRules
 * names it.
 *
 * Header: number (BT-1), type code (BT-3: 380, 381, 386), issue date (BT-2), billing frame (BT-23),
 * profile (BT-24), currency (BT-5), notes (BG-1); the buyer's order reference (BT-13); the delivery
 * (BT-72, BG-15); the payment means (BT-81), the payee's IBAN (BT-84), the payment terms (BT-20) and
 * due date (BT-9); the preceding invoices (BG-3).
 */
final readonly class CiiInvoice
{
    /**
     * @param list<CiiNote>            $notes
     * @param list<CiiLine>            $lines
     * @param list<CiiVatBreakdown>    $vatBreakdown
     * @param list<CiiAllowanceCharge> $allowancesCharges the document's (BG-20, BG-21)
     * @param list<CiiReference>       $precedingInvoices
     */
    public function __construct(
        public string $number,
        public string $typeCode,
        public ?\DateTimeImmutable $issueDate,
        public string $billingFrame,
        public string $profile,
        public string $currency,
        public array $notes,
        public CiiParty $seller,
        public CiiParty $buyer,
        public ?string $buyerOrderReference,
        public ?\DateTimeImmutable $deliveryDate,
        public ?CiiAddress $deliveryAddress,
        public ?string $paymentMeans,
        public ?string $payeeIban,
        public array $lines,
        public array $vatBreakdown,
        public array $allowancesCharges,
        public ?string $paymentTerms,
        public ?\DateTimeImmutable $dueDate,
        public CiiTotals $totals,
        public array $precedingInvoices,
    ) {
    }
}
