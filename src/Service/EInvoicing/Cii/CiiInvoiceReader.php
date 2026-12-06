<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * Reads the CII XML of an invoice (step 6.3b, pure, DOMXPath): what CiiInvoiceWriter writes, and the
 * Factur-X of a supplier. Tolerant to what is optional or missing - an absent text is empty, an absent
 * amount or date null, and CiiRules names what a platform would refuse -, it refuses with a French
 * sentence what it cannot read: a file that is not a CII invoice, a profile it does not know, a
 * currency other than the euro, an amount or a date that is not one.
 *
 * Amounts are rounded half up to the cent (a price may carry up to six decimals, G1.16). A SIREN
 * given as a SIRET (scheme 0009) is read as its first nine digits.
 */
final class CiiInvoiceReader
{
    /** The Factur-X profiles (BT-24) it reads; MINIMUM and BASIC WL carry no line. */
    public const array PROFILES = [
        'urn:factur-x.eu:1p0:minimum' => 'MINIMUM',
        'urn:factur-x.eu:1p0:basicwl' => 'BASIC WL',
        'urn:cen.eu:en16931:2017#compliant#urn:factur-x.eu:1p0:basic' => 'BASIC',
        'urn:cen.eu:en16931:2017' => 'EN 16931',
        'urn:cen.eu:en16931:2017#conformant#urn:factur-x.eu:1p0:extended' => 'EXTENDED',
    ];

    /** @throws CiiReadRefused */
    public static function read(string $xml): CiiInvoice
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = '' !== trim($xml) && $document->loadXML($xml, \LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || CiiInvoiceWriter::RSM !== $document->documentElement?->namespaceURI || 'CrossIndustryInvoice' !== $document->documentElement->localName) {
            throw new CiiReadRefused('Ce fichier n’est pas une facture au format CII (Cross Industry Invoice).');
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('rsm', CiiInvoiceWriter::RSM);
        $xpath->registerNamespace('ram', CiiInvoiceWriter::RAM);
        $xpath->registerNamespace('udt', CiiInvoiceWriter::UDT);
        $xpath->registerNamespace('qdt', CiiInvoiceWriter::QDT);
        $reader = new self($xpath);

        return $reader->invoice($document->documentElement);
    }

    private function __construct(private readonly \DOMXPath $xpath)
    {
    }

    private function invoice(\DOMElement $root): CiiInvoice
    {
        $profile = $this->text('rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID', $root);
        if (!isset(self::PROFILES[$profile])) {
            throw new CiiReadRefused(\sprintf('Profil de facture inconnu (« %s ») : Peyra lit les profils Factur-X %s.', $profile, self::list(array_values(self::PROFILES))));
        }
        $settlementPath = 'rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement';
        $currency = $this->text($settlementPath.'/ram:InvoiceCurrencyCode', $root);
        if ('EUR' !== $currency) {
            throw new CiiReadRefused('' === $currency ? 'La devise de la facture n’est pas indiquée : Peyra ne lit que des factures en euros.' : \sprintf('Cette facture est en %s : Peyra ne lit que des factures en euros.', $currency));
        }
        $settlement = $this->first($settlementPath, $root);
        $agreement = $this->first('rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement', $root);
        $delivery = $this->first('rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery', $root);

        $notes = [];
        foreach ($this->all('rsm:ExchangedDocument/ram:IncludedNote', $root) as $note) {
            $subject = $this->text('ram:SubjectCode', $note);
            $notes[] = new CiiNote($this->text('ram:Content', $note), '' === $subject ? null : $subject);
        }
        $lines = [];
        foreach ($this->all('rsm:SupplyChainTradeTransaction/ram:IncludedSupplyChainTradeLineItem', $root) as $item) {
            $lines[] = $this->line($item);
        }
        $breakdown = [];
        $allowances = [];
        $references = [];
        $paymentMeans = null;
        $iban = null;
        $terms = null;
        $dueDate = null;
        $totals = new CiiTotals(null, null, null, null, null, null, null, null);
        if (null !== $settlement) {
            foreach ($this->all('ram:ApplicableTradeTax', $settlement) as $tax) {
                $breakdown[] = new CiiVatBreakdown(
                    $this->amount('ram:BasisAmount', $tax) ?? Money::zero(),
                    $this->amount('ram:CalculatedAmount', $tax) ?? Money::zero(),
                    $this->text('ram:CategoryCode', $tax),
                    $this->decimal('ram:RateApplicablePercent', $tax),
                    $this->optionalText('ram:ExemptionReason', $tax),
                    $this->optionalText('ram:ExemptionReasonCode', $tax),
                    $this->optionalText('ram:DueDateTypeCode', $tax),
                );
            }
            foreach ($this->all('ram:SpecifiedTradeAllowanceCharge', $settlement) as $allowance) {
                $allowances[] = $this->allowance($allowance);
            }
            $means = $this->first('ram:SpecifiedTradeSettlementPaymentMeans', $settlement);
            if (null !== $means) {
                $paymentMeans = $this->optionalText('ram:TypeCode', $means);
                $iban = $this->optionalText('ram:PayeePartyCreditorFinancialAccount/ram:IBANID', $means);
            }
            $terms = $this->optionalText('ram:SpecifiedTradePaymentTerms/ram:Description', $settlement);
            $dueDate = $this->date('ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString', $settlement);
            $summation = $this->first('ram:SpecifiedTradeSettlementHeaderMonetarySummation', $settlement);
            if (null !== $summation) {
                $totals = new CiiTotals(
                    $this->amount('ram:LineTotalAmount', $summation),
                    $this->amount('ram:AllowanceTotalAmount', $summation),
                    $this->amount('ram:ChargeTotalAmount', $summation),
                    $this->amount('ram:TaxBasisTotalAmount', $summation),
                    $this->amount('ram:TaxTotalAmount', $summation),
                    $this->amount('ram:GrandTotalAmount', $summation),
                    $this->amount('ram:TotalPrepaidAmount', $summation),
                    $this->amount('ram:DuePayableAmount', $summation),
                );
            }
            foreach ($this->all('ram:InvoiceReferencedDocument', $settlement) as $reference) {
                $references[] = new CiiReference($this->text('ram:IssuerAssignedID', $reference), $this->date('ram:FormattedIssueDateTime/qdt:DateTimeString', $reference));
            }
        }
        $shipTo = null === $delivery ? null : $this->first('ram:ShipToTradeParty/ram:PostalTradeAddress', $delivery);

        return new CiiInvoice(
            $this->text('rsm:ExchangedDocument/ram:ID', $root),
            $this->text('rsm:ExchangedDocument/ram:TypeCode', $root),
            $this->date('rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString', $root),
            $this->text('rsm:ExchangedDocumentContext/ram:BusinessProcessSpecifiedDocumentContextParameter/ram:ID', $root),
            $profile,
            $currency,
            $notes,
            $this->party(null === $agreement ? null : $this->first('ram:SellerTradeParty', $agreement)),
            $this->party(null === $agreement ? null : $this->first('ram:BuyerTradeParty', $agreement)),
            null === $agreement ? null : $this->optionalText('ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID', $agreement),
            null === $delivery ? null : $this->date('ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString', $delivery),
            null === $shipTo ? null : $this->address($shipTo),
            $paymentMeans,
            $iban,
            $lines,
            $breakdown,
            $allowances,
            $terms,
            $dueDate,
            $totals,
            $references,
        );
    }

    private function line(\DOMElement $item): CiiLine
    {
        $allowances = [];
        foreach ($this->all('ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeAllowanceCharge', $item) as $allowance) {
            $allowances[] = $this->allowance($allowance);
        }
        $quantity = $this->first('ram:SpecifiedLineTradeDelivery/ram:BilledQuantity', $item);

        return new CiiLine(
            $this->text('ram:AssociatedDocumentLineDocument/ram:LineID', $item),
            $this->optionalText('ram:SpecifiedTradeProduct/ram:SellerAssignedID', $item),
            $this->text('ram:SpecifiedTradeProduct/ram:Name', $item),
            $this->amount('ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount', $item) ?? Money::zero(),
            $this->decimal('ram:SpecifiedLineTradeDelivery/ram:BilledQuantity', $item) ?? BigDecimal::zero(),
            $quantity?->getAttribute('unitCode') ?? '',
            $this->text('ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode', $item),
            $this->decimal('ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent', $item),
            $allowances,
            $this->amount('ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount', $item) ?? Money::zero(),
        );
    }

    private function allowance(\DOMElement $element): CiiAllowanceCharge
    {
        $category = $this->optionalText('ram:CategoryTradeTax/ram:CategoryCode', $element);

        return new CiiAllowanceCharge(
            'true' === $this->text('ram:ChargeIndicator/udt:Indicator', $element),
            $this->amount('ram:ActualAmount', $element) ?? Money::zero(),
            $this->amount('ram:BasisAmount', $element),
            $this->decimal('ram:CalculationPercent', $element),
            $this->optionalText('ram:ReasonCode', $element),
            $this->optionalText('ram:Reason', $element),
            $category,
            null === $category ? null : $this->decimal('ram:CategoryTradeTax/ram:RateApplicablePercent', $element),
        );
    }

    private function party(?\DOMElement $element): CiiParty
    {
        if (null === $element) {
            return new CiiParty('', null, null, null, null);
        }
        $legal = $this->first('ram:SpecifiedLegalOrganization/ram:ID', $element);
        $siren = null === $legal ? null : trim($legal->textContent);
        if (null !== $legal && null !== $siren && '0009' === $legal->getAttribute('schemeID')) {
            $siren = substr($siren, 0, 9);
        }
        $vatNumber = null;
        foreach ($this->all('ram:SpecifiedTaxRegistration/ram:ID', $element) as $registration) {
            if ('VA' === $registration->getAttribute('schemeID')) {
                $vatNumber = trim($registration->textContent);
            }
        }
        $address = $this->first('ram:PostalTradeAddress', $element);

        return new CiiParty(
            $this->text('ram:Name', $element),
            '' === $siren ? null : $siren,
            $this->optionalText('ram:URIUniversalCommunication/ram:URIID', $element),
            null === $address ? null : $this->address($address),
            $vatNumber,
        );
    }

    private function address(\DOMElement $element): CiiAddress
    {
        $lines = [];
        foreach (['LineOne', 'LineTwo', 'LineThree'] as $name) {
            $line = $this->optionalText('ram:'.$name, $element);
            if (null !== $line) {
                $lines[] = $line;
            }
        }

        return new CiiAddress($lines, $this->optionalText('ram:PostcodeCode', $element), $this->optionalText('ram:CityName', $element), $this->text('ram:CountryID', $element));
    }

    private function first(string $path, \DOMNode $context): ?\DOMElement
    {
        $nodes = $this->xpath->query($path, $context);
        $node = false === $nodes ? null : $nodes->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }

    /** @return list<\DOMElement> */
    private function all(string $path, \DOMNode $context): array
    {
        $nodes = $this->xpath->query($path, $context);
        $elements = [];
        foreach (false === $nodes ? [] : $nodes as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    private function text(string $path, \DOMNode $context): string
    {
        return trim($this->first($path, $context)->textContent ?? '');
    }

    private function optionalText(string $path, \DOMNode $context): ?string
    {
        $text = $this->text($path, $context);

        return '' === $text ? null : $text;
    }

    private function amount(string $path, \DOMNode $context): ?Money
    {
        $text = $this->optionalText($path, $context);
        if (null === $text) {
            return null;
        }
        try {
            return Money::euros(BigDecimal::of($text), RoundingMode::HalfUp);
        } catch (MathException) {
            throw new CiiReadRefused(\sprintf('Montant illisible : « %s ».', $text));
        }
    }

    private function decimal(string $path, \DOMNode $context): ?BigDecimal
    {
        $text = $this->optionalText($path, $context);
        if (null === $text) {
            return null;
        }
        try {
            return BigDecimal::of($text);
        } catch (MathException) {
            throw new CiiReadRefused(\sprintf('Nombre illisible : « %s ».', $text));
        }
    }

    /** A date AAAAMMJJ (format 102). */
    private function date(string $path, \DOMNode $context): ?\DateTimeImmutable
    {
        $text = $this->optionalText($path, $context);
        if (null === $text) {
            return null;
        }
        $date = 1 === preg_match('/^\d{8}$/', $text) ? \DateTimeImmutable::createFromFormat('!Ymd', $text) : false;
        if (false === $date || $date->format('Ymd') !== $text) {
            throw new CiiReadRefused(\sprintf('Date illisible : « %s » (attendu : AAAAMMJJ).', $text));
        }

        return $date;
    }

    /** @param list<string> $items */
    private static function list(array $items): string
    {
        $last = array_pop($items);

        return [] === $items ? (string) $last : implode(', ', $items).' et '.$last;
    }
}
