<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\Ca3Calculator;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\VatEntryReading;
use App\Service\Tax\Vat\VatOperation;
use PHPUnit\Framework\TestCase;

/**
 * The CA3 on cases worked out by hand (amounts in the comments): November 2026 of the mock-up 3, a
 * period with intra-community operations and autoliquidation, a credit carried and refunded.
 */
final class Ca3CalculatorTest extends TestCase
{
    use VatFixture;

    /**
     * Maquette 3, November 2026: sales 30 000 + 18 600 at 20 % (9 720), 6 200 at 10 % (620), a machine
     * 6 000 (VAT 1 200 on 445620), purchases 20 000 + 5 920 (VAT 4 000 + 1 184 on 445660). October's
     * liquidation and a draft are not read. Expected: A1 54 800, 08 48 600 / 9 720, 9B 6 200 / 620,
     * 16 = 10 340, 19 = 1 200, 20 = 5 184, 23 = 6 384, TD = 28 = 3 956.
     */
    public function testNovemberOfTheMockUp(): void
    {
        $entries = [
            self::entry(1, 'FV-1', [['411000', '36000.00', ''], ['701000', '', '30000.00'], ['445710', '', '6000.00']]),
            self::entry(2, 'FV-2', [['411000', '22320.00', ''], ['701000', '', '18600.00'], ['445710', '', '3720.00']]),
            self::entry(3, 'FV-3', [['411000', '6820.00', ''], ['704000', '', '6200.00'], ['445710', '', '620.00']]),
            self::entry(4, 'IMMO', [['215400', '6000.00', ''], ['445620', '1200.00', ''], ['404000', '', '7200.00']]),
            self::entry(5, 'FA-1', [['601000', '20000.00', ''], ['445660', '4000.00', ''], ['401000', '', '24000.00']]),
            self::entry(6, 'FA-2', [['606100', '5920.00', ''], ['445660', '1184.00', ''], ['401000', '', '7104.00']]),
            self::entry(7, 'TVA-10', [['445710', '8000.00', ''], ['445660', '', '3000.00'], ['445510', '', '5000.00']]),
            self::entry(8, 'FV-4', [['411000', '120.00', ''], ['701000', '', '100.00'], ['445710', '', '20.00']], false),
        ];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        self::assertCount(1, $reading->drafts);
        self::assertSame([], $reading->apart);
        $ca3 = Ca3Calculator::compute(Ca3Form::of(self::regulatoryOn('2026-11-30')), $reading);

        self::assertSame(54800, $ca3->value('A1')->base);
        self::assertSame([48600, 9720], [$ca3->value('08')->base, $ca3->value('08')->tax]);
        self::assertSame([6200, 620], [$ca3->value('9B')->base, $ca3->value('9B')->tax]);
        self::assertSame(10340, $ca3->value('16')->tax);
        self::assertSame(1200, $ca3->value('19')->tax);
        self::assertSame(5184, $ca3->value('20')->tax);
        self::assertSame(6384, $ca3->value('23')->tax);
        self::assertSame(3956, $ca3->value('TD')->tax);
        self::assertSame(3956, $ca3->value('28')->tax);
        self::assertSame(0, $ca3->value('25')->tax);
        self::assertSame(['FV-1', 'FV-2'], array_map(static fn ($item): string => $item->document, $ca3->sourcesOf('08')));
    }

    /**
     * Hartmann (DE) 1 872 of hardware, VAT autoliquidated 374,40 (445200 / 445660); CadWood (CA) 267 of
     * software, 53,40 autoliquidated; 5 000 delivered to Belgium, 2 000 exported to Switzerland, 1 000
     * sold in France at 20 % (200). Expected: A1 1 000, A3 267, B2 1 872, E1 2 000, F2 5 000; 08 base
     * 3 139 (1 000 + 1 872 + 267), tax 627,80 → 628; 17 = 374; 16 = 628; 20 = 427,80 → 428; TD = 200.
     */
    public function testIntraCommunityOperationsAndAutoliquidation(): void
    {
        $entries = [
            self::entry(1, 'HART', [['601400', '1872.00', ''], ['445660', '374.40', ''], ['445200', '', '374.40'], ['401000', '', '1872.00', 'DE']]),
            self::entry(2, 'CADW', [['651100', '267.00', ''], ['445660', '53.40', ''], ['445200', '', '53.40'], ['401000', '', '267.00', 'CA']]),
            self::entry(3, 'LIC', [['411000', '5000.00', '', 'BE'], ['701000', '', '5000.00']]),
            self::entry(4, 'EXP', [['411000', '2000.00', '', 'CH'], ['701000', '', '2000.00']]),
            self::entry(5, 'FV', [['411000', '1200.00', '', 'FR'], ['701000', '', '1000.00'], ['445710', '', '200.00']]),
        ];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        self::assertSame([], $reading->apart);
        self::assertCount(1, $reading->itemsOf(VatOperation::IntraAcquisition));
        self::assertCount(1, $reading->itemsOf(VatOperation::ForeignServices));
        $ca3 = Ca3Calculator::compute(Ca3Form::of(self::regulatoryOn('2026-11-30')), $reading);

        self::assertSame(1000, $ca3->value('A1')->base);
        self::assertSame(267, $ca3->value('A3')->base);
        self::assertSame(1872, $ca3->value('B2')->base);
        self::assertSame(2000, $ca3->value('E1')->base);
        self::assertSame(5000, $ca3->value('F2')->base);
        self::assertSame([3139, 628], [$ca3->value('08')->base, $ca3->value('08')->tax]);
        self::assertSame(374, $ca3->value('17')->tax);
        self::assertSame(628, $ca3->value('16')->tax);
        self::assertSame(428, $ca3->value('20')->tax);
        self::assertSame(200, $ca3->value('TD')->tax);
    }

    /**
     * A credit of 1 500 carried from the previous return, sales 2 000 (400), a fixed asset 10 000 (2 000),
     * purchases 500 (100), 1 000 refunded. Expected: 16 = 400, 23 = 2 000 + 100 + 1 500 = 3 600,
     * 25 = 3 200, 27 = 2 200, TD = 28 = 0.
     */
    public function testACreditCarriedForwardAndPartlyRefunded(): void
    {
        $entries = [
            self::entry(1, 'FV', [['411000', '2400.00', ''], ['701000', '', '2000.00'], ['445710', '', '400.00']]),
            self::entry(2, 'IMMO', [['218300', '10000.00', ''], ['445620', '2000.00', ''], ['404000', '', '12000.00']]),
            self::entry(3, 'FA', [['606400', '500.00', ''], ['445660', '100.00', ''], ['401000', '', '600.00']]),
        ];
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $ca3 = Ca3Calculator::compute($form, VatEntryReading::read($entries, self::rates(), self::eu()), 1500, 1000);

        self::assertSame(1500, $ca3->value('22')->tax);
        self::assertSame(400, $ca3->value('16')->tax);
        self::assertSame(3600, $ca3->value('23')->tax);
        self::assertSame(3200, $ca3->value('25')->tax);
        self::assertSame(1000, $ca3->value('26')->tax);
        self::assertSame(2200, $ca3->value('27')->tax);
        self::assertSame(0, $ca3->value('TD')->tax);
        self::assertSame(0, $ca3->value('28')->tax);
        self::assertSame([], $form->faults($ca3->values));
        $faults = $form->faults(Ca3Calculator::compute($form, VatEntryReading::read($entries, self::rates(), self::eu()), 1500, 4000)->values);
        self::assertSame('Le remboursement demandé dépasse le crédit de la ligne 25.', $faults['26'] ?? null);
    }

    public function testTheFormOf2025HasTheSameLines(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2025-06-30'));
        self::assertSame('0979', $form->line('A1')?->box);
        self::assertSame('08', $form->taxLine(VatOperation::DomesticSale, 'normal'));
        self::assertSame('I1', $form->taxLine(VatOperation::Import, 'normal'));
        self::assertSame(0, Ca3Calculator::compute($form, VatEntryReading::read([], self::rates(), self::eu()))->value('28')->tax);
    }
}
