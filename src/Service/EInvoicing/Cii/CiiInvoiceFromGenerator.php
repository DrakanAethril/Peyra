<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Enum\Document\DocumentType;
use App\Enum\Document\InvoiceMention;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Service\Document\Generator\PreparedInvoice;
use App\Service\Document\VatLine;
use Brick\Math\BigDecimal;

/**
 * A supplier's invoice of the generator as the CII XML of its Factur-X carries it (step 6.3f, pure):
 * the fictitious supplier is the seller, the addressee printed on the paper the buyer - the dossier's
 * company, or the other company of an anomaly -, routed to the dossier by its electronic address
 * (BT-49). What it says is what the paper prints (PrintedInvoice), faults included: a VAT
 * miscalculated, a wrong total, a price that is not the order's, a mention left out (the due date, the
 * texts of the notes).
 *
 * - type 380, or 381 for a credit note with the invoice it credits (BG-3); billing frame from the
 *   category of the operation and 1;
 * - a line's discount is a line allowance (BG-27, reason 95), the carriage a document charge (BG-21,
 *   reason FC « Port ») at its rate; every line carries VAT (category S);
 * - notes PMD, PMT and AAB with the paper's texts, when printed; no REG note (a fictitious supplier has
 *   no legal form nor capital) and no article code (the generator's lines have none);
 * - the supplier's payment terms (BT-20) and means (BT-81) - a transfer or a direct debit writes no
 *   means, the supplier's IBAN being unknown (BR-61) -, never on a credit note.
 *
 * Texts are written plain, as CiiInvoiceFromSales writes them.
 */
final class CiiInvoiceFromGenerator
{
    public const string LATE_PENALTIES = 'Pénalités de retard : trois fois le taux d’intérêt légal.';
    public const string RECOVERY_FEE = 'Indemnité forfaitaire pour frais de recouvrement : 40 €.';
    public const string EARLY_PAYMENT = 'Pas d’escompte pour paiement anticipé.';

    /**
     * @param array{name: string, lines: list<string>, siren: ?string, vatNumber: ?string} $recipient the addressee the paper prints
     * @param string                                                                        $route     the dossier's SIREN, its electronic address on the platform
     */
    public static function map(PreparedInvoice $invoice, array $recipient, string $route, CiiCodes $codes): CiiInvoice
    {
        $printed = $invoice->printed;
        $supplier = $invoice->supplier;
        $creditNote = DocumentType::CreditNote === $printed->type;
        if (!$printed->facturX || null === $printed->number || null === $supplier->getSiren() || DocumentType::Receipt === $printed->type) {
            throw new \LogicException('Only a numbered Factur-X invoice or credit note of a supplier with a SIREN has an XML.');
        }

        $lines = [];
        foreach ($printed->lines as $index => $row) {
            $line = $row['line'];
            $allowances = [];
            if (null !== $line->discount) {
                $discount = $codes->lineDiscount();
                $allowances[] = new CiiAllowanceCharge(false, $line->discountAmount(), $line->gross(), $line->discount, $discount['code'], $discount['reason']);
            }
            $lines[] = new CiiLine((string) ($index + 1), null, CiiInvoiceFromSales::plain($line->designation), $line->unitPrice, $line->quantity, $codes->unit($line->unit), 'S', $line->rate, $allowances, $row['amount']);
        }

        $charges = [];
        if (null !== $printed->shipping && null !== $printed->shippingRate) {
            $charge = $codes->shippingCharge();
            $charges[] = new CiiAllowanceCharge(true, $printed->shipping, null, null, $charge['code'], $charge['reason'], 'S', $printed->shippingRate);
        }

        $notes = [];
        foreach ([[InvoiceMention::LatePenalties, self::LATE_PENALTIES, 'late_penalties'], [InvoiceMention::RecoveryFee, self::RECOVERY_FEE, 'recovery_fee'], [InvoiceMention::EarlyPayment, self::EARLY_PAYMENT, 'cash_discount']] as [$mention, $text, $subject]) {
            if (\in_array($mention, $printed->mentions, true)) {
                $notes[] = new CiiNote(CiiInvoiceFromSales::plain($text), $codes->noteSubject($subject));
            }
        }

        $method = $supplier->getPaymentMethod();
        $paymentMeans = $creditNote || PaymentMethod::Transfer === $method || PaymentMethod::DirectDebit === $method ? null : $codes->paymentMeans($method);
        $siren = $supplier->getSiren();
        $sellerAddress = new CiiAddress(
            array_values(array_map(CiiInvoiceFromSales::plain(...), array_filter([$supplier->getStreet(), $supplier->getStreet2()], static fn (?string $line): bool => null !== $line && '' !== $line))),
            $supplier->getPostalCode(),
            null === $supplier->getCity() ? null : CiiInvoiceFromSales::plain($supplier->getCity()),
            $supplier->getCountry(),
        );
        $lineTotal = $printed->lineTotal ?? $printed->totalExcludingTax;

        return new CiiInvoice(
            $printed->number,
            $codes->invoiceType($creditNote ? SalesDocumentType::CreditNote : SalesDocumentType::Invoice),
            $printed->date,
            $printed->category->code().'1',
            $codes->profile(),
            $codes->currency(),
            $notes,
            new CiiParty(CiiInvoiceFromSales::plain($supplier->getName()), $siren, $siren, $sellerAddress, $supplier->getVatNumber()),
            new CiiParty(CiiInvoiceFromSales::plain($recipient['name']), $recipient['siren'], $route, CiiInvoiceFromSales::printedAddress($recipient['lines']), $recipient['vatNumber']),
            $printed->orderReference,
            $printed->deliveryDate,
            null,
            $paymentMeans,
            null,
            $lines,
            array_map(static fn (VatLine $line): CiiVatBreakdown => new CiiVatBreakdown($line->base, $line->vat, 'S', BigDecimal::of($line->rate)), $printed->vatLines),
            $charges,
            $creditNote ? null : CiiInvoiceFromSales::plain($supplier->getPaymentTerms()->label()),
            $creditNote ? null : $printed->dueDate,
            new CiiTotals($lineTotal, null, $printed->shipping, $printed->totalExcludingTax, $printed->totalVat, $printed->totalIncludingTax, null, $printed->totalIncludingTax),
            $creditNote && null !== $printed->creditedInvoice ? [new CiiReference($printed->creditedInvoice, null)] : [],
        );
    }
}
