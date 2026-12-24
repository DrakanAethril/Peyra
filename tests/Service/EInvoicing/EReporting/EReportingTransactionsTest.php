<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\EInvoicing\EReporting\EReportingB2cLine;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingInternationalLine;
use App\Service\EInvoicing\EReporting\EReportingPurchase;
use App\Service\EInvoicing\EReporting\EReportingSale;
use App\Service\EInvoicing\EReporting\EReportingTransactions;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * What a period transmits (step 6.3h), worked by hand on the cases of donnees/facture-electronique/
 * e-reporting.yaml, `demo_cases`.
 */
final class EReportingTransactionsTest extends TestCase
{
    public function testPrivateCustomersAreAggregatedByDayCategoryAndRate(): void
    {
        // FV-2026-0258, Vial, placard et pose, services for the VAT: 1 300,00 HT at 10 %, VAT 130,00.
        $vial = self::sale('FV-2026-0258', '2026-11-10', 'S', [['10', 130000, 13000]], [['10', 80000, 'B'], ['10', 50000, 'S']]);
        // FV-2026-0261, the counter, offcuts of wood: 600,00 HT at 20 %, VAT 120,00.
        $counter = self::sale('FV-2026-0261', '2026-11-18', 'B', [['20', 60000, 12000]], [['20', 60000, 'B']]);
        // Another sale at the counter the same day, and a credit note on it.
        $other = self::sale('FV-2026-0262', '2026-11-18', 'B', [['20', 15000, 3000]], [['20', 15000, 'B']]);
        $credit = self::sale('AV-2026-0011', '2026-11-18', 'B', [['20', 5000, 1000]], [['20', 5000, 'B']], EReportingSale::CREDIT_NOTE);

        $content = EReportingTransactions::of([$vial, $counter, $other, $credit], [], [], '552100554', true);

        self::assertSame([
            ['2026-11-10', 'TPS1', '10', '1300.00', '130.00', ['FV-2026-0258']],
            ['2026-11-18', 'TLB1', '20', '700.00', '140.00', ['FV-2026-0261', 'FV-2026-0262', 'AV-2026-0011']],
        ], self::b2c($content));
        self::assertSame([], $content->international);
        self::assertFalse($content->isEmpty());
    }

    public function testADocumentOfBothIsSplitLineByLineTheVatToTheCent(): void
    {
        // 1 000,00 of goods (701) and 333,33 of fitting (706) at 20 %: VAT 266,67 on 1 333,33.
        $sale = self::sale('FV-2026-0270', '2026-11-12', 'M', [['20', 133333, 26667]], [['20', 100000, 'B'], ['20', 33333, 'S']]);

        // TPS1: 333,33 × 20 % = 66,666 → 66,67; TLB1, the largest, takes what is left: 266,67 - 66,67 = 200,00.
        self::assertSame([['TLB1', '20', 100000, 20000], ['TPS1', '20', 33333, 6667]], EReportingTransactions::b2cParts($sale));
    }

    public function testACashDiscountSplitsTheBaseByTheLargestRemainder(): void
    {
        // 100,00 of goods and 100,00 of services, the net financial base 199,99, VAT 40,00.
        $sale = self::sale('FV-2026-0271', '2026-11-12', 'M', [['20', 19999, 4000]], [['20', 10000, 'B'], ['20', 10000, 'S']]);

        // 99,995 each: the cent left goes to the first; TPS1 9 999 × 20 % = 1 999,8 → 2 000; TLB1 4 000 - 2 000.
        self::assertSame([['TLB1', '20', 10000, 2000], ['TPS1', '20', 9999, 2000]], EReportingTransactions::b2cParts($sale));
    }

    public function testCarriageAndFreeLinesFollowTheGoods(): void
    {
        $sale = self::sale('FV-2026-0272', '2026-11-12', null, [['20', 52000, 10400]], [['20', 50000, 'B'], ['20', 2000, null]]);

        self::assertSame([['TLB1', '20', 52000, 10400]], EReportingTransactions::b2cParts($sale));
    }

    public function testAPrivateCustomerAbroadWithoutFrenchVatIsTnt1(): void
    {
        $sale = self::sale('FV-2026-0273', '2026-11-12', 'B', [['0', 90000, 0]], [['0', 90000, 'B']], EReportingSale::INVOICE, true, 'CH');

        self::assertSame([['TNT1', '0', 90000, 0]], EReportingTransactions::b2cParts($sale));
    }

    public function testInternationalSalesOneByOneAndDomesticProfessionalsOutOfScope(): void
    {
        // FV-2026-0209, Chalets Muller (Switzerland), exportation: 11 350,00 HT, no VAT.
        $export = self::sale('FV-2026-0209', '2026-09-08', 'B', [['0', 1135000, 0]], [['0', 1093000, 'B'], ['0', 42000, null]], EReportingSale::INVOICE, false, 'CH', 'CHE-999.999.999');
        $credit = self::sale('AV-2026-0008', '2026-09-09', 'B', [['0', 42000, 0]], [['0', 42000, null]], EReportingSale::CREDIT_NOTE, false, 'CH', 'CHE-999.999.999');
        $domestic = self::sale('FV-2026-0210', '2026-09-08', 'B', [['20', 100000, 20000]], [['20', 100000, 'B']], EReportingSale::INVOICE, false);

        $content = EReportingTransactions::of([$export, $credit, $domestic], [], [], '552100554', true);

        self::assertSame([
            ['sale', 'FV-2026-0209', 'Client', 'CH', 'CHE-999.999.999', 'LB', '11350.00', '0.00'],
            ['sale', 'AV-2026-0008', 'Client', 'CH', 'CHE-999.999.999', 'LB', '-420.00', '0.00'],
        ], self::international($content));
        self::assertSame(['FV-2026-0210'], array_column($content->outOfScope, 'number'));
        self::assertSame([], $content->b2c);
    }

    public function testForeignPurchasesWithTheCategoryProposedOrChosen(): void
    {
        // HAR-2026-0231, Hartmann Beschläge (Germany), acquisition: 2 796,00 HT, VAT autoliquidated 559,20.
        $hartmann = new EReportingPurchase(7, 'HAR-2026-0231', new \DateTimeImmutable('2026-09-10'), 'F0006', 'Hartmann Beschläge', 'DE', 'DE999999999', 'LB', [new VatLine('20.00', Money::cents(279600), Money::cents(55920))]);
        $cadwood = new EReportingPurchase(8, 'CW-INV-261001', new \DateTimeImmutable('2026-09-01'), 'F0007', 'CadWood Software', 'CA', null, 'PS', [new VatLine('20', Money::cents(26700), Money::cents(5340))]);

        $proposed = EReportingTransactions::of([], [$hartmann, $cadwood], [], '552100554', true);
        $chosen = EReportingTransactions::of([], [$hartmann, $cadwood], ['F0006|HAR-2026-0231' => 'LBPS'], '552100554', true);

        self::assertSame([
            ['purchase', 'CW-INV-261001', 'CadWood Software', 'CA', null, 'PS', '267.00', '53.40'],
            ['purchase', 'HAR-2026-0231', 'Hartmann Beschläge', 'DE', 'DE999999999', 'LB', '2796.00', '559.20'],
        ], self::international($proposed));
        self::assertSame('LBPS', $chosen->international[1]->category);
        self::assertSame('LB', $chosen->international[1]->proposedCategory);
        self::assertSame('20', $chosen->international[1]->byRate[0]->rate);
    }

    /** A till's day (step 9D.B), 01/09/2026 at the Auberge: 1 396,00 at 10 % and 216,00 of alcohol served on the spot at 20 %, services; 18,00 of the shop at 5,5 %, goods. */
    public function testATillsDayGivesOneLineByCategoryAndRate(): void
    {
        $till = self::sale('Z-2026-0217', '2026-09-01', null, [['10', 139600, 13960], ['20', 21600, 4320], ['5.5', 1800, 99]], [['10', 139600, 'S'], ['20', 21600, 'S'], ['5.5', 1800, 'B']], EReportingSale::TILL);

        self::assertSame([
            ['2026-09-01', 'TLB1', '5.5', '18.00', '0.99', ['Z-2026-0217']],
            ['2026-09-01', 'TPS1', '20', '216.00', '43.20', ['Z-2026-0217']],
            ['2026-09-01', 'TPS1', '10', '1396.00', '139.60', ['Z-2026-0217']],
        ], self::b2c(EReportingTransactions::of([$till], [], [], '999631979', true)));
    }

    public function testNothingToTransmit(): void
    {
        $domestic = self::sale('FV-2026-0210', '2026-09-08', 'B', [['20', 100000, 20000]], [['20', 100000, 'B']], EReportingSale::INVOICE, false);

        self::assertTrue(EReportingTransactions::of([$domestic], [], [], '552100554', true)->isEmpty());
    }

    public function testTheFrozenContentReadsBackAsWritten(): void
    {
        $vial = self::sale('FV-2026-0258', '2026-11-10', 'S', [['10', 130000, 13000]], [['10', 130000, 'S']]);
        $export = self::sale('FV-2026-0209', '2026-09-08', 'B', [['0', 1135000, 0]], [['0', 1135000, 'B']], EReportingSale::INVOICE, false, 'CH', 'CHE-999.999.999');
        $content = EReportingTransactions::of([$vial, $export], [], [], '552100554', false);

        $row = json_decode((string) json_encode($content->toArray()), true);
        self::assertIsArray($row);
        self::assertSame($content->toArray(), EReportingContent::fromArray($row)->toArray());
    }

    public function testAllocationAndRounding(): void
    {
        self::assertSame([3334, 3333, 3333], EReportingTransactions::allocate(10000, [1, 1, 1]));
        self::assertSame([-3334, -3333, -3333], EReportingTransactions::allocate(-10000, [1, 1, 1]));
        self::assertSame([500, 0], EReportingTransactions::allocate(500, [0, 0]));
        self::assertSame(14, EReportingTransactions::vatOf(250, '5.5'));
        self::assertSame(13, EReportingTransactions::vatOf(245, '5.5'));
        self::assertSame('5.5', EReportingTransactions::rateKey('5.50'));
        self::assertSame('0', EReportingTransactions::rateKey('0.00'));
    }

    /**
     * @param list<array{string, int, int}>      $vatLines rate, base, VAT
     * @param list<array{string, int, ?string}> $lines    rate, net, letter
     */
    private static function sale(string $number, string $date, ?string $category, array $vatLines, array $lines, string $type = EReportingSale::INVOICE, bool $individual = true, string $country = 'FR', ?string $vatNumber = null): EReportingSale
    {
        return new EReportingSale(
            null,
            $number,
            $type,
            new \DateTimeImmutable($date),
            'Client',
            $individual,
            $country,
            $vatNumber,
            $category,
            array_map(static fn (array $line): VatLine => new VatLine($line[0], Money::cents($line[1]), Money::cents($line[2])), $vatLines),
            array_map(static fn (array $line): array => ['rate' => $line[0], 'net' => $line[1], 'letter' => $line[2]], $lines),
        );
    }

    /** @return list<array{string, string, string, string, string, list<string>}> */
    private static function b2c(EReportingContent $content): array
    {
        return array_map(static fn (EReportingB2cLine $line): array => [$line->day->format('Y-m-d'), $line->category, $line->rate, (string) $line->base->toDecimal(), (string) $line->vat->toDecimal(), array_column($line->sources, 'number')], $content->b2c);
    }

    /** @return list<array{string, string, string, string, ?string, ?string, string, string}> */
    private static function international(EReportingContent $content): array
    {
        return array_map(static fn (EReportingInternationalLine $line): array => [$line->direction, $line->number, $line->party, $line->country, $line->partyId, $line->category, (string) $line->base()->toDecimal(), (string) $line->vat()->toDecimal()], $content->international);
    }
}
