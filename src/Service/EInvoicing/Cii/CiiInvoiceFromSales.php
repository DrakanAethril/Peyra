<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Entity\Dossier\Company;
use App\Entity\Sales\SalesDocument;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Tax\Vat\VatBooks;
use Brick\Math\BigDecimal;

/**
 * A validated invoice, credit note or deposit invoice as the CII XML carries it (step 6.3b), field by
 * field as `correspondance-bt.yaml` (plan, prepared data) says - the seller is the dossier's company,
 * the buyer the customer **frozen** on the document (its print), never their fiche:
 *
 * - type 380 / 381 / 386; billing frame from the category of the operation (B, S, M) and 1, or 4 for
 *   a final invoice that deducts deposits, or 2 for a customer paying cash (« comptant »);
 * - a line's discount is a line allowance (BG-27, reason 95), the cash discount a document allowance
 *   per rate (BG-20), the deposits a final invoice deducts BT-113 and preceding invoices (BG-3), as
 *   is a credit note's invoice;
 * - VAT category S for a rate, else by the buyer's country: K (intra-community supply) inside the
 *   Union, G (export) outside it, AE (reverse charge) in France - with their exemption; BT-8 = 5
 *   when the option for VAT on debits is frozen on the document;
 * - notes REG (form, capital, registry), and on an invoice or a deposit invoice the texts of its PDF:
 *   late penalties (PMD), the recovery fee (PMT), the cash discount (AAB); the payment terms and
 *   means of the customer (BT-20, BT-81), with the company's IBAN (BT-84) - a transfer without an IBAN
 *   writes no payment means at all (the norm requires the account of a transfer, BR-61);
 * - the delivery address (BG-15) only when it differs from the customer's, the delivery date (BT-72)
 *   only when the chain's delivery note is dated another day than the invoice.
 *
 * Texts are written plain: a narrow or non-breaking space becomes a space, a typographic apostrophe
 * a straight one.
 */
final readonly class CiiInvoiceFromSales
{
    public function __construct(
        private CiiCodes $codes,
        private RegulatoryReader $regulatory,
    ) {
    }

    public function of(SalesDocument $document): CiiInvoice
    {
        $euCountries = VatBooks::euCountries($this->regulatory->of($document->getDossier())->at($document->getDate()));

        return self::map($document, $document->getDossier()->getCompany(), $euCountries, $this->codes);
    }

    /** @param list<string> $euCountries the member states (`fiscal.vat.eu_member_states`) */
    public static function map(SalesDocument $document, Company $company, array $euCountries, CiiCodes $codes): CiiInvoice
    {
        $type = $document->getType();
        $print = $document->getCustomerPrint();
        $number = $document->getNumber();
        if (!$type->isInvoicing() || null === $print || null === $number) {
            throw new \LogicException('Only a validated invoice, credit note or deposit invoice has an e-invoice.');
        }
        $customer = $document->getCustomer();
        $buyerAddress = self::printedAddress($print['lines']);
        $category = static fn (string $rate): string => self::category($rate, $buyerAddress->country, $euCountries);
        $totals = $document->getTotals();
        $deposits = $totals->deposits;
        $paysCash = PaymentTermKind::Immediate === $customer->getPaymentTerms()->getKind();
        $isBill = SalesDocumentType::CreditNote !== $type;

        $lines = [];
        $lineSums = [];
        foreach ($document->getLines() as $index => $line) {
            $key = (string) BigDecimal::of($line->rate)->strippedOfTrailingZeros();
            $amount = $totals->lineAmounts[$index] ?? $line->net();
            $lineSums[$key] = ($lineSums[$key] ?? Money::zero())->plus($amount);
            $allowances = [];
            if (null !== $line->discount && !$line->discount->isZero()) {
                $discount = $codes->lineDiscount();
                $allowances[] = new CiiAllowanceCharge(false, $line->discountAmount(), $line->gross(), $line->discount, $discount['code'], $discount['reason']);
            }
            $lines[] = new CiiLine((string) ($index + 1), $line->article, self::plain($line->designation), $line->unitPrice, $line->quantity, $codes->unit($line->unit), $category($key), BigDecimal::of($key), $allowances, $amount);
        }

        $breakdown = [];
        $documentAllowances = [];
        foreach ($totals->vatLines as $vatLine) {
            $rateCategory = $category($vatLine->rate);
            $exemption = 'S' === $rateCategory ? null : $codes->exemption($rateCategory);
            $breakdown[] = new CiiVatBreakdown($vatLine->base, $vatLine->vat, $rateCategory, BigDecimal::of($vatLine->rate), $exemption['reason'] ?? null, $exemption['code'] ?? null, true === $document->getDebitsOption() ? '5' : null);
            $lineSum = $lineSums[$vatLine->rate] ?? $vatLine->base;
            $escompte = $lineSum->minus($vatLine->base);
            if ($escompte->isPositive()) {
                $documentAllowances[] = new CiiAllowanceCharge(false, $escompte, $lineSum, $document->getCashDiscountRate(), null, $codes->cashDiscountReason(), $rateCategory, BigDecimal::of($vatLine->rate));
            }
        }

        $categoryCode = $document->getOperationCategory()?->code();
        $frame = null === $categoryCode ? '' : $categoryCode.match (true) {
            [] !== $deposits => '4',
            SalesDocumentType::Invoice === $type && $paysCash => '2',
            default => '1',
        };

        $notes = [new CiiNote(self::legalNote($company), $codes->noteSubject('legal'))];
        if ($isBill) {
            $notes[] = new CiiNote('En cas de retard de paiement, pénalités au taux de trois fois le taux d\'intérêt légal.', $codes->noteSubject('late_penalties'));
            $notes[] = new CiiNote('Indemnité forfaitaire pour frais de recouvrement due en cas de retard : 40 €.', $codes->noteSubject('recovery_fee'));
            $cashDiscount = $document->getCashDiscount();
            $notes[] = new CiiNote(null === $cashDiscount ? 'Escompte pour paiement anticipé : néant.' : self::plain(\sprintf('Escompte de %s pour paiement comptant, déduit ci-dessus.', FrenchFormat::percent($cashDiscount))), $codes->noteSubject('cash_discount'));
        }

        $method = $customer->getPaymentMethod();
        $iban = PaymentMethod::Transfer === $method || PaymentMethod::DirectDebit === $method ? $company->getIban() : null;
        $paymentMeans = $isBill && (PaymentMethod::Transfer !== $method || null !== $iban) ? $codes->paymentMeans($method) : null;

        $delivery = $document->getDeliveryAddress();
        $shipTo = null !== $delivery && $delivery->differsFrom($print['lines']) ? new CiiAddress(array_map(self::plain(...), $delivery->lines), $delivery->postalCode, self::plain($delivery->city), $delivery->country) : null;

        $preceding = [];
        $source = $document->getSource();
        if (SalesDocumentType::CreditNote === $type && null !== $source && null !== $source->getNumber()) {
            $preceding[] = new CiiReference($source->getNumber(), $source->getDate());
        }
        foreach ($deposits as $deposit) {
            $preceding[] = new CiiReference($deposit->number, $deposit->date);
        }

        $siren = $company->getSiren();
        $buyerSiren = $print['siren'];

        return new CiiInvoice(
            $number,
            $codes->invoiceType($type),
            $document->getDate(),
            $frame,
            $codes->profile(),
            $codes->currency(),
            $notes,
            new CiiParty(self::plain($company->getName()), $siren, $siren, new CiiAddress(array_values(array_filter([$company->getStreet(), $company->getStreet2()], static fn (?string $line): bool => null !== $line && '' !== $line)), $company->getPostalCode(), $company->getCity(), 'FR'), $company->getVatNumber()),
            new CiiParty(self::plain($print['name']), $buyerSiren, $buyerSiren, $buyerAddress, $print['vatNumber']),
            null === $document->getReference() ? null : self::plain($document->getReference()),
            SalesDocumentType::Invoice === $type ? self::deliveryDate($document) : null,
            $shipTo,
            $paymentMeans,
            null === $paymentMeans ? null : $iban,
            $lines,
            $breakdown,
            $documentAllowances,
            $isBill ? self::plain(\sprintf('%s, par %s', $customer->getPaymentTerms()->label(), mb_strtolower($method->label()))) : null,
            $isBill ? $document->getDueDate() : null,
            new CiiTotals(
                $totals->excludingTax,
                $totals->cashDiscount->isZero() ? null : $totals->cashDiscount,
                null,
                $totals->netFinancial(),
                $totals->vat,
                $totals->includingTax,
                $totals->depositsDeducted->isZero() ? null : $totals->depositsDeducted,
                $totals->amountDue,
            ),
            $preceding,
        );
    }

    /**
     * The customer's address as SalesDocuments::print() froze it: the street lines, then « postal
     * code city », then the country's code unless France.
     *
     * @param list<string> $lines
     */
    public static function printedAddress(array $lines): CiiAddress
    {
        $country = 'FR';
        if ([] !== $lines && 1 === preg_match('/^[A-Z]{2}$/', $lines[\count($lines) - 1])) {
            $country = (string) array_pop($lines);
        }
        $postalCode = null;
        $city = null;
        $last = array_pop($lines);
        if (null !== $last) {
            if (1 === preg_match('/^(\S*\d\S*)\s+(.+)$/u', $last, $match)) {
                [, $postalCode, $city] = $match;
            } elseif (1 === preg_match('/\d/', $last)) {
                $postalCode = $last;
            } else {
                $city = $last;
            }
        }

        return new CiiAddress(\array_slice(array_map(self::plain(...), $lines), 0, 3), $postalCode, null === $city ? null : self::plain($city), $country);
    }

    /**
     * The VAT category of a rate: S when it carries VAT; without, by the buyer's country - K inside
     * the Union, G outside, AE in France.
     *
     * @param list<string> $euCountries
     */
    public static function category(string $rate, string $buyerCountry, array $euCountries): string
    {
        if (BigDecimal::of($rate)->isPositive()) {
            return 'S';
        }
        if ('FR' === $buyerCountry) {
            return 'AE';
        }

        return \in_array($buyerCountry, $euCountries, true) ? 'K' : 'G';
    }

    /** « SARL au capital de 80 000,00 € - RCS Saint-Étienne 999 412 736 » (BT-33). */
    public static function legalNote(Company $company): string
    {
        $siren = $company->getSiren();
        $grouped = 1 === preg_match('/^\d{9}$/', $siren) ? substr($siren, 0, 3).' '.substr($siren, 3, 3).' '.substr($siren, 6) : $siren;
        $form = $company->getLegalForm();
        $text = $form->shortName().($form->hasCapital() ? ' au capital de '.FrenchFormat::amountInEuros($company->getCapital()) : '');
        $text .= null === $company->getRcsCity() ? ' - SIREN '.$grouped : \sprintf(' - RCS %s %s', $company->getRcsCity(), $grouped);

        return self::plain($text);
    }

    /** Narrow and non-breaking spaces as spaces, typographic apostrophes straight. */
    public static function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{00A0}", '’'], [' ', ' ', "'"], $text);
    }

    /** The day the chain's delivery note delivered, when it is not the invoice's. */
    private static function deliveryDate(SalesDocument $invoice): ?\DateTimeImmutable
    {
        for ($source = $invoice->getSource(); null !== $source; $source = $source->getSource()) {
            if (SalesDocumentType::Delivery === $source->getType()) {
                return $source->getDate()->format('Y-m-d') === $invoice->getDate()->format('Y-m-d') ? null : $source->getDate();
            }
        }

        return null;
    }
}
