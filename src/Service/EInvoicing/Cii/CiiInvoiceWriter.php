<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Writes an invoice as the CII XML (UN/CEFACT Cross Industry Invoice D22B) of the profile EN 16931
 * (step 6.3b, pure): the elements in the order of the Factur-X 1.09.2 EN16931 schema, amounts with two
 * decimals, quantities, prices' percentages and rates without trailing zeros, dates AAAAMMJJ
 * (format 102). Only what the invoice carries is written: an empty text, a null amount or date leaves
 * its element out (CiiRules says what a platform would then refuse).
 *
 * Identifier schemes are the syntax's: a SIREN is written under 0002 (G1.73), the electronic address
 * under 0225 (norm XP Z12-012, not read: A-VERIFIER.md), a VAT number under VA.
 */
final class CiiInvoiceWriter
{
    public const string RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    public const string RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
    public const string UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
    public const string QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';
    public const string SIREN_SCHEME = '0002';
    public const string ELECTRONIC_ADDRESS_SCHEME = '0225';

    public static function write(CiiInvoice $invoice): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $root = $document->createElementNS(self::RSM, 'rsm:CrossIndustryInvoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:qdt', self::QDT);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::RAM);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::UDT);
        $document->appendChild($root);

        $context = self::rsm($root, 'ExchangedDocumentContext');
        if ('' !== $invoice->billingFrame) {
            self::ram(self::ram($context, 'BusinessProcessSpecifiedDocumentContextParameter'), 'ID', $invoice->billingFrame);
        }
        self::ram(self::ram($context, 'GuidelineSpecifiedDocumentContextParameter'), 'ID', $invoice->profile);

        $header = self::rsm($root, 'ExchangedDocument');
        self::ram($header, 'ID', $invoice->number);
        self::ram($header, 'TypeCode', $invoice->typeCode);
        if (null !== $invoice->issueDate) {
            self::date(self::ram($header, 'IssueDateTime'), $invoice->issueDate);
        }
        foreach ($invoice->notes as $note) {
            $element = self::ram($header, 'IncludedNote');
            self::ram($element, 'Content', $note->content);
            if (null !== $note->subject) {
                self::ram($element, 'SubjectCode', $note->subject);
            }
        }

        $transaction = self::rsm($root, 'SupplyChainTradeTransaction');
        foreach ($invoice->lines as $line) {
            self::line($transaction, $line);
        }

        $agreement = self::ram($transaction, 'ApplicableHeaderTradeAgreement');
        self::party(self::ram($agreement, 'SellerTradeParty'), $invoice->seller);
        self::party(self::ram($agreement, 'BuyerTradeParty'), $invoice->buyer);
        if (null !== $invoice->buyerOrderReference && '' !== $invoice->buyerOrderReference) {
            self::ram(self::ram($agreement, 'BuyerOrderReferencedDocument'), 'IssuerAssignedID', $invoice->buyerOrderReference);
        }

        $delivery = self::ram($transaction, 'ApplicableHeaderTradeDelivery');
        if (null !== $invoice->deliveryAddress) {
            self::address(self::ram(self::ram($delivery, 'ShipToTradeParty'), 'PostalTradeAddress'), $invoice->deliveryAddress);
        }
        if (null !== $invoice->deliveryDate) {
            self::date(self::ram(self::ram($delivery, 'ActualDeliverySupplyChainEvent'), 'OccurrenceDateTime'), $invoice->deliveryDate);
        }

        $settlement = self::ram($transaction, 'ApplicableHeaderTradeSettlement');
        self::ram($settlement, 'InvoiceCurrencyCode', $invoice->currency);
        if (null !== $invoice->paymentMeans) {
            $means = self::ram($settlement, 'SpecifiedTradeSettlementPaymentMeans');
            self::ram($means, 'TypeCode', $invoice->paymentMeans);
            if (null !== $invoice->payeeIban) {
                self::ram(self::ram($means, 'PayeePartyCreditorFinancialAccount'), 'IBANID', $invoice->payeeIban);
            }
        }
        foreach ($invoice->vatBreakdown as $breakdown) {
            $tax = self::ram($settlement, 'ApplicableTradeTax');
            self::ram($tax, 'CalculatedAmount', self::amount($breakdown->vat));
            self::ram($tax, 'TypeCode', 'VAT');
            if (null !== $breakdown->exemptionReason) {
                self::ram($tax, 'ExemptionReason', $breakdown->exemptionReason);
            }
            self::ram($tax, 'BasisAmount', self::amount($breakdown->base));
            self::ram($tax, 'CategoryCode', $breakdown->category);
            if (null !== $breakdown->exemptionCode) {
                self::ram($tax, 'ExemptionReasonCode', $breakdown->exemptionCode);
            }
            if (null !== $breakdown->dueDateTypeCode) {
                self::ram($tax, 'DueDateTypeCode', $breakdown->dueDateTypeCode);
            }
            if (null !== $breakdown->rate) {
                self::ram($tax, 'RateApplicablePercent', self::decimal($breakdown->rate));
            }
        }
        foreach ($invoice->allowancesCharges as $allowance) {
            self::allowance($settlement, $allowance, true);
        }
        if (null !== $invoice->paymentTerms || null !== $invoice->dueDate) {
            $terms = self::ram($settlement, 'SpecifiedTradePaymentTerms');
            if (null !== $invoice->paymentTerms) {
                self::ram($terms, 'Description', $invoice->paymentTerms);
            }
            if (null !== $invoice->dueDate) {
                self::date(self::ram($terms, 'DueDateDateTime'), $invoice->dueDate);
            }
        }
        $totals = $invoice->totals;
        $summation = self::ram($settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation');
        self::optionalAmount($summation, 'LineTotalAmount', $totals->lineTotal);
        self::optionalAmount($summation, 'ChargeTotalAmount', $totals->chargeTotal);
        self::optionalAmount($summation, 'AllowanceTotalAmount', $totals->allowanceTotal);
        self::optionalAmount($summation, 'TaxBasisTotalAmount', $totals->taxBasisTotal);
        if (null !== $totals->taxTotal) {
            self::ram($summation, 'TaxTotalAmount', self::amount($totals->taxTotal))->setAttribute('currencyID', $invoice->currency);
        }
        self::optionalAmount($summation, 'GrandTotalAmount', $totals->grandTotal);
        self::optionalAmount($summation, 'TotalPrepaidAmount', $totals->prepaid);
        self::optionalAmount($summation, 'DuePayableAmount', $totals->duePayable);
        foreach ($invoice->precedingInvoices as $reference) {
            $element = self::ram($settlement, 'InvoiceReferencedDocument');
            self::ram($element, 'IssuerAssignedID', $reference->number);
            if (null !== $reference->date) {
                self::element(self::ram($element, 'FormattedIssueDateTime'), self::QDT, 'qdt:DateTimeString', $reference->date->format('Ymd'))->setAttribute('format', '102');
            }
        }

        $xml = $document->saveXML();
        if (false === $xml) {
            throw new \RuntimeException('The CII XML could not be written.');
        }

        return $xml;
    }

    /** « 8680.00 »: two decimals, a point, no thousands separator (G1.14). */
    public static function amount(Money $amount): string
    {
        return (string) $amount->toDecimal()->toScale(2);
    }

    /** « 20 », « 5.5 », « 2.4 »: an exact decimal without its trailing zeros. */
    public static function decimal(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }

    private static function line(\DOMElement $transaction, CiiLine $line): void
    {
        $item = self::ram($transaction, 'IncludedSupplyChainTradeLineItem');
        self::ram(self::ram($item, 'AssociatedDocumentLineDocument'), 'LineID', $line->id);
        $product = self::ram($item, 'SpecifiedTradeProduct');
        if (null !== $line->articleCode && '' !== $line->articleCode) {
            self::ram($product, 'SellerAssignedID', $line->articleCode);
        }
        self::ram($product, 'Name', $line->name);
        self::ram(self::ram(self::ram($item, 'SpecifiedLineTradeAgreement'), 'NetPriceProductTradePrice'), 'ChargeAmount', self::amount($line->netPrice));
        self::ram(self::ram($item, 'SpecifiedLineTradeDelivery'), 'BilledQuantity', self::decimal($line->quantity))->setAttribute('unitCode', $line->unitCode);
        $settlement = self::ram($item, 'SpecifiedLineTradeSettlement');
        $tax = self::ram($settlement, 'ApplicableTradeTax');
        self::ram($tax, 'TypeCode', 'VAT');
        self::ram($tax, 'CategoryCode', $line->category);
        if (null !== $line->rate) {
            self::ram($tax, 'RateApplicablePercent', self::decimal($line->rate));
        }
        foreach ($line->allowances as $allowance) {
            self::allowance($settlement, $allowance, false);
        }
        self::ram(self::ram($settlement, 'SpecifiedTradeSettlementLineMonetarySummation'), 'LineTotalAmount', self::amount($line->total));
    }

    private static function allowance(\DOMElement $parent, CiiAllowanceCharge $allowance, bool $documentLevel): void
    {
        $element = self::ram($parent, 'SpecifiedTradeAllowanceCharge');
        self::element($element, self::UDT, 'udt:Indicator', $allowance->charge ? 'true' : 'false', self::ram($element, 'ChargeIndicator'));
        if (null !== $allowance->percent) {
            self::ram($element, 'CalculationPercent', self::decimal($allowance->percent));
        }
        if (null !== $allowance->base) {
            self::ram($element, 'BasisAmount', self::amount($allowance->base));
        }
        self::ram($element, 'ActualAmount', self::amount($allowance->amount));
        if (null !== $allowance->reasonCode) {
            self::ram($element, 'ReasonCode', $allowance->reasonCode);
        }
        if (null !== $allowance->reason) {
            self::ram($element, 'Reason', $allowance->reason);
        }
        if ($documentLevel && null !== $allowance->category) {
            $tax = self::ram($element, 'CategoryTradeTax');
            self::ram($tax, 'TypeCode', 'VAT');
            self::ram($tax, 'CategoryCode', $allowance->category);
            if (null !== $allowance->rate) {
                self::ram($tax, 'RateApplicablePercent', self::decimal($allowance->rate));
            }
        }
    }

    private static function party(\DOMElement $element, CiiParty $party): void
    {
        self::ram($element, 'Name', $party->name);
        if (null !== $party->siren && '' !== $party->siren) {
            self::ram(self::ram($element, 'SpecifiedLegalOrganization'), 'ID', $party->siren)->setAttribute('schemeID', self::SIREN_SCHEME);
        }
        if (null !== $party->address) {
            self::address(self::ram($element, 'PostalTradeAddress'), $party->address);
        }
        if (null !== $party->electronicAddress && '' !== $party->electronicAddress) {
            self::ram(self::ram($element, 'URIUniversalCommunication'), 'URIID', $party->electronicAddress)->setAttribute('schemeID', self::ELECTRONIC_ADDRESS_SCHEME);
        }
        if (null !== $party->vatNumber && '' !== $party->vatNumber) {
            self::ram(self::ram($element, 'SpecifiedTaxRegistration'), 'ID', $party->vatNumber)->setAttribute('schemeID', 'VA');
        }
    }

    private static function address(\DOMElement $element, CiiAddress $address): void
    {
        if (null !== $address->postalCode && '' !== $address->postalCode) {
            self::ram($element, 'PostcodeCode', $address->postalCode);
        }
        foreach ($address->lines as $index => $line) {
            self::ram($element, ['LineOne', 'LineTwo', 'LineThree'][$index], $line);
        }
        if (null !== $address->city && '' !== $address->city) {
            self::ram($element, 'CityName', $address->city);
        }
        self::ram($element, 'CountryID', $address->country);
    }

    private static function date(\DOMElement $parent, \DateTimeImmutable $date): void
    {
        self::element($parent, self::UDT, 'udt:DateTimeString', $date->format('Ymd'))->setAttribute('format', '102');
    }

    private static function optionalAmount(\DOMElement $parent, string $name, ?Money $amount): void
    {
        if (null !== $amount) {
            self::ram($parent, $name, self::amount($amount));
        }
    }

    private static function rsm(\DOMElement $parent, string $name): \DOMElement
    {
        return self::element($parent, self::RSM, 'rsm:'.$name);
    }

    private static function ram(\DOMElement $parent, string $name, ?string $text = null): \DOMElement
    {
        return self::element($parent, self::RAM, 'ram:'.$name, $text);
    }

    /** A child of `$into` (of `$parent` when not given), with its text. */
    private static function element(\DOMElement $parent, string $namespace, string $name, ?string $text = null, ?\DOMElement $into = null): \DOMElement
    {
        $document = $parent->ownerDocument ?? throw new \LogicException('An element belongs to a document.');
        $element = $document->createElementNS($namespace, $name);
        if (null !== $text) {
            $element->appendChild($document->createTextNode($text));
        }
        ($into ?? $parent)->appendChild($element);

        return $element;
    }
}
