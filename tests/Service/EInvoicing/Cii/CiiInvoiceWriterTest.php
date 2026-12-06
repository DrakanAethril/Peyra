<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Cii;

use App\Enum\EInvoicing\OperationCategory;
use App\Enum\Sales\SalesDocumentType;
use App\Service\Document\VatLine;
use App\Service\EInvoicing\Cii\CiiInvoice;
use App\Service\EInvoicing\Cii\CiiInvoiceFromSales;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiInvoiceWriter;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Service\Sales\SalesDeposit;
use App\Service\Shared\Money;
use App\Tests\Support\SalesInvoiceFixtures as F;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CII XML of a sales invoice (step 6.3b): FV-2026-0257 of the demonstration gives, canonicalised,
 * the reference XML of the prepared data (tests/Fixtures/EInvoicing, its comments removed); what is
 * written reads back and writes again the same; every kind of invoicing document is valid against
 * the Factur-X 1.09.2 EN16931 schema.
 */
final class CiiInvoiceWriterTest extends TestCase
{
    public function testTheDemonstrationInvoiceGivesTheReferenceXml(): void
    {
        $xml = CiiInvoiceWriter::write(CiiInvoiceFromSales::map(F::fv0257(), F::company(), F::EU, F::codes()));

        self::assertSame(self::canonical((string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FV-2026-0257.xml')), self::canonical($xml));
    }

    #[DataProvider('documents')]
    public function testEveryInvoicingDocumentIsValidAgainstTheSchemaAndReadsBackTheSame(string $case): void
    {
        $xml = CiiInvoiceWriter::write(self::invoice($case));

        self::assertSame([], self::schema()->errors($xml));
        self::assertSame($xml, CiiInvoiceWriter::write(CiiInvoiceReader::read($xml)));
    }

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        foreach (['invoice', 'credit note', 'deposit invoice', 'final invoice after a deposit', 'intra-community supply', 'export', 'cash discount'] as $case) {
            yield $case => [$case];
        }
    }

    public function testTheSupplierInvoiceOfTheReferenceIsValidToo(): void
    {
        $xml = (string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FA-2611-0457.xml');

        self::assertSame([], self::schema()->errors($xml));
        $written = CiiInvoiceWriter::write(CiiInvoiceReader::read($xml));
        self::assertSame([], self::schema()->errors($written));
        self::assertSame($written, CiiInvoiceWriter::write(CiiInvoiceReader::read($written)));
    }

    public function testTheSchemaNamesWhatIsWrong(): void
    {
        $xml = CiiInvoiceWriter::write(self::invoice('invoice'));
        $broken = str_replace('<ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>', '', $xml);

        $errors = self::schema()->errors($broken);
        self::assertNotSame([], $errors);
        self::assertStringStartsWith('Ligne ', $errors[0]);
        self::assertStringContainsString('InvoiceCurrencyCode', implode(' ', $errors));
        self::assertSame(['Le fichier n’est pas un XML bien formé.'], \array_slice(self::schema()->errors('<rsm:'), 0, 1));
    }

    private static function invoice(string $case): CiiInvoice
    {
        $dossier = F::dossier();
        $peyrard = F::peyrard($dossier);
        $doors = [F::line('PF006', 'Bloc-porte intérieur chêne massif 83 × 204', 'pièce', '5', '640.00')];
        $document = match ($case) {
            'invoice' => F::fv0257(),
            'credit note' => F::validated(SalesDocumentType::CreditNote, $peyrard, 'AV-2026-0012', '2026-11-20', [$doors[0]], source: F::fv0257()),
            'deposit invoice' => F::validated(SalesDocumentType::Deposit, $peyrard, 'AC-2026-0003', '2026-10-01', [F::line(null, 'Acompte de 30 % sur la commande BC-2026-0031', 'forfait', '1', '600.00')]),
            'final invoice after a deposit' => F::validated(SalesDocumentType::Invoice, $peyrard, 'FV-2026-0260', '2026-11-10', [F::line('ES001', 'Escalier droit chêne', 'pièce', '1', '2000.00')], '2027-01-14', deposits: [new SalesDeposit('AC-2026-0003', new \DateTimeImmutable('2026-10-01'), [new VatLine('20', Money::euros('600.00'), Money::euros('120.00'))], false)]),
            'intra-community supply' => F::validated(SalesDocumentType::Invoice, F::legno($dossier), 'FV-2026-0261', '2026-11-12', [F::line('PF006', 'Bloc-porte intérieur chêne massif 83 × 204', 'pièce', '5', '640.00', '0')], '2027-01-11'),
            'export' => F::validated(SalesDocumentType::Invoice, F::muller($dossier), 'FV-2026-0262', '2026-11-13', [F::line(null, 'Escalier quart tournant', 'pièce', '2', '1500.00', '0', '5')], '2026-12-13', OperationCategory::Goods, false),
            'cash discount' => F::validated(SalesDocumentType::Invoice, $peyrard, 'FV-2026-0263', '2026-11-16', [F::line(null, 'Habillage d’escalier', 'm linéaire', '12.5', '80.00', '20', '4'), F::line(null, 'Pose', 'heure de pose', '3', '45.00', '10')], '2027-01-14', OperationCategory::Both, cashDiscount: '2'),
            default => throw new \LogicException($case),
        };

        return CiiInvoiceFromSales::map($document, F::company(), F::EU, F::codes());
    }

    private static function schema(): CiiSchema
    {
        return new CiiSchema(\dirname(__DIR__, 4).'/config/einvoicing/xsd/Factur-X_1.09.2_EN16931.xsd');
    }

    /** The XML canonicalised (C14N), blanks between elements and comments dropped. */
    private static function canonical(string $xml): string
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = false;
        self::assertTrue($document->loadXML($xml));

        return (string) $document->C14N();
    }
}
