<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Cii;

use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiReadRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading a CII invoice (step 6.3b): the supplier invoice FA-2611-0457 of the prepared data gives the
 * figures of its mock-up, and what Peyra cannot read is refused with a sentence, never guessed.
 */
final class CiiInvoiceReaderTest extends TestCase
{
    public function testTheSupplierInvoiceReadsAsItsMockUp(): void
    {
        $invoice = CiiInvoiceReader::read(self::fa0457());

        self::assertSame('FA-2611-0457', $invoice->number);
        self::assertSame('380', $invoice->typeCode);
        self::assertSame('B1', $invoice->billingFrame);
        self::assertSame('2026-11-12', $invoice->issueDate?->format('Y-m-d'));
        self::assertSame('512904337', $invoice->seller->siren);
        self::assertSame('FR41512904337', $invoice->seller->vatNumber);
        self::assertSame('999412736', $invoice->buyer->siren);
        self::assertSame('CF-0098', $invoice->buyerOrderReference);
        self::assertSame('2026-11-10', $invoice->deliveryDate?->format('Y-m-d'));
        self::assertSame('20', $invoice->paymentMeans);
        self::assertSame('2026-12-12', $invoice->dueDate?->format('Y-m-d'));

        $totals = $invoice->totals;
        self::assertSame(['2622.00', '85.00', '2707.00', '541.40', '3248.40', '3248.40'], [
            (string) $totals->lineTotal?->toDecimal(), (string) $totals->chargeTotal?->toDecimal(), (string) $totals->taxBasisTotal?->toDecimal(),
            (string) $totals->taxTotal?->toDecimal(), (string) $totals->grandTotal?->toDecimal(), (string) $totals->duePayable?->toDecimal(),
        ]);

        $line = $invoice->lines[0];
        self::assertSame('CHE-AV-27', $line->articleCode);
        self::assertSame('2622.00', $line->total->toDecimal()->__toString());
        self::assertCount(1, $line->allowances);
        self::assertSame('138.00', $line->allowances[0]->amount->toDecimal()->__toString());
        self::assertSame('2760.00', $line->allowances[0]->base?->toDecimal()->__toString());
        self::assertSame('5', (string) $line->allowances[0]->percent?->strippedOfTrailingZeros());

        self::assertCount(1, $invoice->allowancesCharges);
        self::assertTrue($invoice->allowancesCharges[0]->charge);
        self::assertSame('85.00', $invoice->allowancesCharges[0]->amount->toDecimal()->__toString());
        self::assertSame('2707.00', $invoice->vatBreakdown[0]->base->toDecimal()->__toString());
        self::assertSame('S', $invoice->vatBreakdown[0]->category);
    }

    #[DataProvider('refusals')]
    public function testWhatCannotBeReadIsRefusedWithASentence(string $xml, string $sentence): void
    {
        try {
            CiiInvoiceReader::read($xml);
            self::fail('Refused expected.');
        } catch (CiiReadRefused $refused) {
            self::assertStringContainsString($sentence, $refused->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        $xml = self::fa0457();
        yield 'not XML' => ['ceci n’est pas un fichier XML', 'n’est pas une facture au format CII'];
        yield 'not CII' => ['<?xml version="1.0"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>', 'n’est pas une facture au format CII'];
        yield 'unknown profile' => [str_replace('urn:cen.eu:en16931:2017', 'urn:inconnu', $xml), 'Profil de facture inconnu'];
        yield 'another currency' => [str_replace('>EUR<', '>USD<', $xml), 'Cette facture est en USD'];
        yield 'an unreadable amount' => [str_replace('<ram:GrandTotalAmount>3248.40', '<ram:GrandTotalAmount>3 248,40', $xml), 'Montant illisible : « 3 248,40 »'];
        yield 'an unreadable date' => [str_replace('>20261112<', '>12/11/2026<', $xml), 'Date illisible : « 12/11/2026 »'];
    }

    private static function fa0457(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 3).'/Fixtures/EInvoicing/FA-2611-0457.xml');
    }
}
