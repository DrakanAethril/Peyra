<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\VatEntryFact;
use App\Service\Tax\Vat\VatEntryReading;
use App\Service\Tax\Vat\VatItem;
use App\Service\Tax\Vat\VatOperation;
use PHPUnit\Framework\TestCase;

final class VatEntryReadingTest extends TestCase
{
    use VatFixture;

    /** One invoice at 20 % (1 000 → 200) and 10 % (500 → 50) on two lines of 445710: each tax finds its base. */
    public function testSplitsAnInvoiceAtTwoRates(): void
    {
        $reading = VatEntryReading::read([self::entry(1, 'FV', [['411000', '1800.00', ''], ['701000', '', '1000.00'], ['704000', '', '500.00'], ['445710', '', '50.00'], ['445710', '', '200.00']])], self::rates(), self::eu());

        self::assertSame([], $reading->apart);
        $items = array_map(static fn (VatItem $item): array => [$item->rate, $item->base, $item->tax], $reading->items);
        self::assertSame([['intermediate', 50000, 5000], ['normal', 100000, 20000]], $items);
    }

    /**
     * Step 9E.R1a: an entry posted before « a line for each rate » credits 707100 once for groceries at 5,5 % (174,80) and at 20 % (15,20).
     * 159,04 ÷ 20 % = 795,20, what is left of 970,00 is 174,80, whose tax at 5,5 % is 9,61: both rates read. Nothing else adds up.
     */
    public function testTwoRatesBookedOnOneLine(): void
    {
        $entry = static fn (string $total, string $tax): VatEntryFact => self::entry(1, 'FV', [['411000', $total, ''], ['707100', '', '190.00'], ['707500', '', '780.00'], ['445713', '', '9.61'], ['445712', '', $tax]]);
        $reading = VatEntryReading::read([$entry('1138.65', '159.04')], self::rates(), self::eu());
        self::assertSame([], $reading->apart);
        self::assertSame([['reduced', 17_480, 961, ['707100', '707500']], ['normal', 79_520, 15_904, ['707100', '707500']]], array_map(static fn (VatItem $item): array => [$item->rate, $item->base, $item->tax, $item->baseAccounts], $reading->items));

        // One euro of tax too many: no two rates give 970,00, the entry stays apart with the whole tax.
        $wrong = VatEntryReading::read([$entry('1139.65', '160.04')], self::rates(), self::eu());
        self::assertSame([[], [16_965]], [$wrong->items, array_map(static fn ($apart): int => $apart->tax, $wrong->apart)]);
    }

    /** A payment moves 100 of VAT on receipts to 445710: due now, on a base of 100 / 20 % = 500. */
    public function testVatOnReceiptsBecomesDueWithItsPayment(): void
    {
        $reading = VatEntryReading::read([self::entry(1, 'REG', [['512100', '600.00', ''], ['411000', '', '600.00'], ['445800', '100.00', ''], ['445710', '', '100.00']], true, ['normal'])], self::rates(), self::eu());

        self::assertCount(1, $reading->items);
        self::assertSame([VatOperation::DomesticSale, 'normal', 50000, 10000], [$reading->items[0]->operation, $reading->items[0]->rate, $reading->items[0]->base, $reading->items[0]->tax]);
    }

    /**
     * Receipts typed as plain entries (step 9B.5): the rate reads on what the customer paid - whole, rejected by the
     * bank, or with 45,60 of disbursements that bear no VAT -, and stays unknown when two rates could be meant.
     */
    public function testAReceiptWithoutItsInvoiceReadsItsRateOnWhatWasPaid(): void
    {
        $reading = VatEntryReading::read([
            self::entry(1, 'VIR', [['512100', '600.00', ''], ['411000', '', '600.00'], ['445800', '100.00', ''], ['445710', '', '100.00']]),
            self::entry(2, 'REJ', [['411000', '462.00', ''], ['512100', '', '462.00'], ['445710', '77.00', ''], ['445800', '', '77.00']]),
            self::entry(3, 'DEB', [['512100', '825.60', ''], ['411000', '', '825.60'], ['445800', '130.00', ''], ['445710', '', '130.00']]),
            self::entry(4, 'DOUTE', [['512100', '2000.00', ''], ['411000', '', '2000.00'], ['445800', '100.00', ''], ['445710', '', '100.00']]),
        ], self::rates(), self::eu());

        self::assertSame([['normal', 50000, 10000], ['normal', -38500, -7700], ['normal', 65000, 13000]], array_map(static fn (VatItem $item): array => [$item->rate, $item->base, $item->tax], $reading->items));
        self::assertSame(['DOUTE'], array_map(static fn ($apart): string => $apart->document, $reading->apart));
    }

    /** A provision of 600,00 received from a customer: 100,00 of VAT due at once, on the 500,00 of the advance (4191). */
    public function testAProvisionReadsItsRateOnTheAdvance(): void
    {
        $reading = VatEntryReading::read([self::entry(1, 'PROV', [['512100', '600.00', ''], ['419100', '', '500.00'], ['445710', '', '100.00']])], self::rates(), self::eu());

        self::assertSame([], $reading->apart);
        self::assertSame([['normal', 50000, 10000]], array_map(static fn (VatItem $item): array => [$item->rate, $item->base, $item->tax], $reading->items));
    }

    /** 150 of VAT on 1 000 is no rate of the millésime; a sale with no VAT in France is set apart too. */
    public function testSetsApartWhatDoesNotRead(): void
    {
        $reading = VatEntryReading::read([
            self::entry(1, 'FV-15', [['411000', '1150.00', ''], ['701000', '', '1000.00'], ['445710', '', '150.00']]),
            self::entry(2, 'FV-0', [['411000', '300.00', '', 'FR'], ['706000', '', '300.00']]),
            self::entry(3, 'FA', [['606400', '50.00', ''], ['445660', '7.00', ''], ['401000', '', '57.00']]),
        ], self::rates(), self::eu());

        self::assertSame(['FV-15', 'FV-0'], array_map(static fn ($apart): string => $apart->document, $reading->apart));
        self::assertSame(15000, $reading->apart[0]->tax);
        self::assertCount(1, $reading->items);
        self::assertSame([VatOperation::DeductibleOther, null, 700], [$reading->items[0]->operation, $reading->items[0]->rate, $reading->items[0]->tax]);
    }

    /**
     * The van sold 7 500,00 + VAT 1 500,00 (review 3.9): the way-out entry carries the dotation's complement
     * (2 150,00 on 681120) and the book value out (2 508,33 on 657000) beside the price; the rate reads on the
     * product 757000 alone, 20 %.
     */
    public function testASaleOfAFixedAssetReadsOnItsPrice(): void
    {
        $reading = VatEntryReading::read([self::entry(1, 'CES-I07', [
            ['681120', '2150.00', ''], ['281820', '', '2150.00'], ['281820', '18991.67', ''], ['657000', '2508.33', ''],
            ['218200', '', '21500.00'], ['462000', '9000.00', ''], ['757000', '', '7500.00'], ['445710', '', '1500.00'],
        ])], self::rates(), self::eu());

        self::assertSame([], $reading->apart);
        self::assertSame([[VatOperation::DomesticSale, 'normal', 750000, 150000]], array_map(static fn (VatItem $item): array => [$item->operation, $item->rate, $item->base, $item->tax], $reading->items));
    }

    /** Goods from outside the Union with autoliquidated VAT are an import, deducted on line 20 with its « dont ». */
    public function testAnImportIsAutoliquidated(): void
    {
        $reading = VatEntryReading::read([self::entry(1, 'IMP', [['607000', '1000.00', ''], ['445660', '200.00', ''], ['445200', '', '200.00'], ['401000', '', '1000.00', 'CN']])], self::rates(), self::eu());

        self::assertSame([VatOperation::Import, VatOperation::DeductibleImport], array_map(static fn (VatItem $item): VatOperation => $item->operation, $reading->items));
    }

    /**
     * Services sold without VAT abroad (step 9C.4; notice 3310-NOT-CA3-SD 2026, line E2): Geneva 8 500,00 and
     * Turin 6 500,00 are no export nor intra-community supply; goods stay so, their port (708) with them; an
     * invoice of goods and services splits; a private person or Monaco is taxed in France.
     */
    public function testServicesToABusinessAbroadAreNeitherExportNorSupply(): void
    {
        $reading = VatEntryReading::read([
            self::entry(1, 'GE', [['411000', '8500.00', '', 'CH'], ['706400', '', '8500.00']]),
            self::entry(2, 'TO', [['411000', '6500.00', '', 'IT'], ['706400', '', '6500.00']]),
            self::entry(3, 'LIV', [['411000', '7940.00', '', 'IT'], ['701000', '', '7680.00'], ['708500', '', '260.00']]),
            self::entry(4, 'MIXTE', [['411000', '1500.00', '', 'DE'], ['707000', '', '1000.00'], ['706000', '', '500.00']]),
            self::entry(5, 'MC', [['411000', '100.00', '', 'MC'], ['706000', '', '100.00']]),
        ], self::rates(), self::eu());

        self::assertSame([
            [VatOperation::ForeignServiceSupply, 'GE', 850000],
            [VatOperation::ForeignServiceSupply, 'TO', 650000],
            [VatOperation::IntraSupply, 'LIV', 794000],
            [VatOperation::IntraSupply, 'MIXTE', 100000],
            [VatOperation::ForeignServiceSupply, 'MIXTE', 50000],
        ], array_map(static fn (VatItem $item): array => [$item->operation, $item->document, $item->base], $reading->items));
        self::assertSame(['MC'], array_map(static fn ($apart): string => $apart->document, $reading->apart));
    }
}
