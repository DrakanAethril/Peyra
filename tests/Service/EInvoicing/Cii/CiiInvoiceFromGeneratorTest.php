<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Cii;

use App\Entity\Dossier\Dossier;
use App\Entity\ThirdParty\PaymentTerms;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Document\InvoiceMention;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Document\Generator\InvoiceCalculator;
use App\Service\Document\Generator\InvoiceCharter;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Document\Generator\InvoiceOrder;
use App\Service\Document\Generator\InvoiceRules;
use App\Service\Document\Generator\PreparedInvoice;
use App\Service\EInvoicing\Cii\CiiInvoiceFromGenerator;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiInvoiceWriter;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Tests\Support\SalesInvoiceFixtures as F;
use PHPUnit\Framework\TestCase;

/**
 * A supplier's invoice of the generator in Factur-X (step 6.3f): FA-2611-0457 of the Scierie du
 * Haut-Forez gives the reference XML of the prepared data, canonicalised, but for what the generator
 * does not know - the supplier's legal note (REG) and its article code (BT-155); the anomalies are
 * written in the XML as the paper prints them.
 */
final class CiiInvoiceFromGeneratorTest extends TestCase
{
    public function testTheScieriesInvoiceGivesTheReferenceXml(): void
    {
        $xml = CiiInvoiceWriter::write(self::cii(self::fa0457()));

        self::assertSame([], self::schema()->errors($xml));
        self::assertSame(self::canonical(self::reference()), self::canonical($xml));
    }

    public function testTheAnomaliesAreWrittenInTheXmlAsOnPaper(): void
    {
        $vat = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['faults' => ['vat_miscalculated']]))));
        self::assertSame(54104, $vat->vatBreakdown[0]->vat->cents);
        self::assertSame(324804, $vat->totals->grandTotal?->cents);

        $total = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['faults' => ['wrong_total']]))));
        self::assertSame(328440, $total->totals->grandTotal?->cents);
        self::assertSame(328440, $total->totals->duePayable?->cents);

        $order = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['faults' => ['order_mismatch']]))));
        self::assertSame(110500, $order->lines[0]->netPrice->cents);
        self::assertSame(251940, $order->lines[0]->total->cents);

        $mention = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['missingMention' => InvoiceMention::DueDate->value]))));
        self::assertNull($mention->dueDate);
        $notes = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['missingMention' => InvoiceMention::LatePenalties->value]))));
        self::assertSame(['PMT', 'AAB'], array_map(static fn ($note): ?string => $note->subject, $notes->notes));

        $wrong = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['faults' => ['wrong_recipient']]))));
        self::assertSame(InvoiceGenerator::WRONG_RECIPIENT['name'], $wrong->buyer->name);
        self::assertSame('999412736', $wrong->buyer->siren);

        $other = CiiInvoiceReader::read(CiiInvoiceWriter::write(self::cii(self::fa0457(['faults' => ['other_company']]))));
        self::assertSame(InvoiceGenerator::OTHER_COMPANY['siren'], $other->buyer->siren);
        self::assertSame('999412736', $other->buyer->electronicAddress);
    }

    public function testACreditNoteNamesTheInvoiceItCredits(): void
    {
        $invoice = self::cii(self::fa0457(['kind' => 'credit_note', 'number' => 'AV-2611-0012', 'orderReference' => 'FA-2611-0457']));

        self::assertSame('381', $invoice->typeCode);
        self::assertSame('FA-2611-0457', $invoice->precedingInvoices[0]->number);
        self::assertNull($invoice->buyerOrderReference);
        self::assertNull($invoice->paymentTerms);
        self::assertSame([], self::schema()->errors(CiiInvoiceWriter::write($invoice)));
    }

    public function testAFacturXRefusesWhatThePlatformWouldReject(): void
    {
        foreach ([['faults' => ['duplicate']], ['missingMention' => 'number'], ['missingMention' => 'supplier_siren'], ['missingMention' => 'supplier_vat_number'], ['kind' => 'receipt', 'orderReference' => '', 'dueDate' => ''], ['line_rate_0' => '0'], ['faults' => ['wrong_recipient', 'other_company']]] as $change) {
            $order = InvoiceOrder::fromParameters($change + self::parameters());
            self::assertNull(InvoiceRules::check($order, static fn (): bool => true), json_encode($change, \JSON_THROW_ON_ERROR));
        }
        $paper = InvoiceOrder::fromParameters(['format' => '', 'faults' => ['other_company']] + self::parameters());
        self::assertNull(InvoiceRules::check($paper, static fn (): bool => true));
        self::assertArrayHasKey('faults', $paper->errors);
    }

    /** @param array<string, mixed> $change */
    private static function fa0457(array $change = []): PreparedInvoice
    {
        $order = InvoiceOrder::fromParameters($change + self::parameters());
        $operation = InvoiceRules::check($order, static fn (string $code): bool => 'F0001' === $code);
        self::assertNotNull($operation, json_encode($order->errors, \JSON_THROW_ON_ERROR));
        $supplier = self::scierie(F::dossier());

        return new PreparedInvoice($operation, $supplier, InvoiceCalculator::print($operation, $operation->dueDate ?? $supplier->getPaymentTerms()->dueDate($operation->date)), InvoiceCharter::of('F0001', $supplier->getName()));
    }

    private static function cii(PreparedInvoice $invoice): \App\Service\EInvoicing\Cii\CiiInvoice
    {
        $company = F::company();

        return CiiInvoiceFromGenerator::map($invoice, InvoiceGenerator::recipient($company, $invoice), $company->getSiren(), F::codes());
    }

    /** @return array<string, mixed> FA-2611-0457 as the teacher types it in the generator */
    private static function parameters(): array
    {
        return [
            'format' => 'facturx',
            'supplier' => 'F0001',
            'number' => 'FA-2611-0457',
            'date' => '2026-11-12',
            'orderReference' => 'CF-0098',
            'deliveryDate' => '2026-11-10',
            'shipping' => '8500',
            'line_designation_0' => 'Chêne avivé 27 mm, qualité menuiserie',
            'line_unit_0' => 'm³',
            'line_quantity_0' => '2,40',
            'line_price_0' => '115000',
            'line_discount_0' => '5',
            'line_rate_0' => '20',
        ];
    }

    /** The Scierie of the demonstration (fixtures/demo/third_parties.yaml), paying by cheque as the reference says. */
    private static function scierie(Dossier $dossier): ThirdParty
    {
        $supplier = new ThirdParty($dossier, 'F0001', ThirdPartyKind::Supplier, 'Scierie du Haut-Forez');
        $supplier->identify('512904337', 'FR41512904337');
        $supplier->locate('ZA des Granges', null, '42600', 'Montbrison', 'FR', null, null, null);
        $supplier->settle(new PaymentTerms(PaymentTermKind::Net, 30), PaymentMethod::Cheque, null);

        return $supplier;
    }

    /** The reference, but for its supplier's legal note and its article code, which the generator does not know. */
    private static function reference(): string
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = false;
        self::assertTrue($document->loadXML((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FA-2611-0457.xml')));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        foreach ([...$xpath->query('//ram:IncludedNote[ram:SubjectCode="REG"]') ?: [], ...$xpath->query('//ram:SellerAssignedID') ?: []] as $node) {
            $node->parentNode?->removeChild($node);
        }

        // Written again as Peyra writes it: its decimals stripped of their trailing zeros (2.40 → 2.4).
        return CiiInvoiceWriter::write(CiiInvoiceReader::read((string) $document->saveXML()));
    }

    private static function schema(): CiiSchema
    {
        return new CiiSchema(\dirname(__DIR__, 4).'/config/einvoicing/xsd/Factur-X_1.09.2_EN16931.xsd');
    }

    private static function canonical(string $xml): string
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = false;
        self::assertTrue($document->loadXML($xml));

        return (string) $document->C14N();
    }
}
