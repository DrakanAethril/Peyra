<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Accounting\Entry\GridLine;
use App\Service\Tax\Vat\Ca3Calculator;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Value;
use App\Service\Tax\Vat\VatCheck;
use App\Service\Tax\Vat\VatEntryFact;
use App\Service\Tax\Vat\VatEntryReading;
use App\Service\Tax\Vat\VatReconciliation;
use App\Service\Tax\Vat\VatSettlement;
use PHPUnit\Framework\TestCase;

/**
 * The cadrage and the liquidation entry on cases worked out by hand (amounts in the comments): November
 * 2026 of the mock-up 3, a credit carried with a rounding, a cadrage gap.
 */
final class VatSettlementTest extends TestCase
{
    use VatFixture;

    /**
     * Maquette 3: sales 48 600 at 20 % (9 720) and 6 200 at 10 % (620), a machine (1 200 on 445620),
     * purchases (5 184 on 445660); October's liquidation and a draft not read. Cadrage: 54 800,00 /
     * 54 800, 10 340,00 / 10 340, 5 184,00 / 5 184, 1 200,00 / 1 200, no gap. Liquidation: 445710
     * D 10 340 ; 445620 C 1 200 ; 445660 C 5 184 ; 445510 C 3 956 ; totals 10 340.
     */
    public function testNovemberOfTheMockUp(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $entries = self::november();
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        $ca3 = Ca3Calculator::compute($form, $reading);

        $checks = VatReconciliation::reconcile($form, $ca3->values, $ca3, $reading, $entries);
        self::assertSame(
            [
                ['Chiffre d’affaires (comptes 70)', 5480000, 54800, 0],
                ['TVA collectée (4457)', 1034000, 10340, 0],
                ['TVA déductible sur ABS (4456)', 518400, 5184, 0],
                ['TVA déductible sur immobilisations (44562)', 120000, 1200, 0],
            ],
            array_map(static fn (VatCheck $check): array => [$check->label, $check->accounting, $check->declared, $check->gap()], $checks),
        );
        self::assertSame(0, VatReconciliation::gaps($checks));

        $settlement = VatSettlement::propose($form, $ca3->values, $reading, 'OD', new \DateTimeImmutable('2026-11-30'), 'TVA-2026-11', 'Liquidation de la TVA');
        self::assertNull($settlement->fault);
        self::assertSame(0, $settlement->rounding);
        self::assertNotNull($settlement->entry);
        self::assertSame([
            ['445710', 1034000, 0],
            ['445620', 0, 120000],
            ['445660', 0, 518400],
            ['445510', 0, 395600],
        ], self::lines($settlement->entry->lines));
        self::assertSame(1034000, $settlement->entry->totalDebit());
        self::assertSame(1034000, $settlement->entry->totalCredit());

        $payment = VatSettlement::payment($form, $ca3->values, 'BQ1', '512100', new \DateTimeImmutable('2026-12-15'), 'TVA-2026-11', 'Paiement de la TVA');
        self::assertNotNull($payment);
        self::assertSame([['445510', 395600, 0], ['512100', 0, 395600]], self::lines($payment->lines));
    }

    /**
     * A sale 5 002,00 at 20 % (1 000,40), purchases 15 001,00 (3 000,20), a credit of 500 carried. CA3:
     * 16 = 1 000, 20 = 3 000, 22 = 500, 23 = 3 500, 25 = 27 = 2 500, 28 = 0. Cadrage: 1 000,40 / 1 000,
     * a gap of 0,40 that is the rounding (no écart). Liquidation: 445710 D 1 000,40 ; 445670 D 2 000
     * (2 500 to carry less the 500 imputed) ; 445660 C 3 000,20 ; 758000 C 0,20 ; totals 3 000,40. No
     * payment.
     */
    public function testCreditCarriedWithItsRounding(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $entries = [
            self::entry(1, 'FV-1', [['411000', '6002.40', ''], ['701000', '', '5002.00'], ['445710', '', '1000.40']]),
            self::entry(2, 'FA-1', [['601000', '15001.00', ''], ['445660', '3000.20', ''], ['401000', '', '18001.20']]),
        ];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        $ca3 = Ca3Calculator::compute($form, $reading, 500);
        self::assertSame([1000, 3000, 2500, 0], [$ca3->value('16')->tax, $ca3->value('20')->tax, $ca3->value('27')->tax, $ca3->value('28')->tax]);

        $collected = VatReconciliation::reconcile($form, $ca3->values, $ca3, $reading, $entries)[1];
        self::assertSame([100040, 1000, 40, 40, 0, 0], [$collected->accounting, $collected->declared, $collected->gap(), $collected->rounding, $collected->unread, $collected->typed]);
        self::assertTrue($collected->isOk());

        $settlement = VatSettlement::propose($form, $ca3->values, $reading, 'OD', new \DateTimeImmutable('2026-11-30'), 'TVA-2026-11', 'Liquidation');
        self::assertNotNull($settlement->entry);
        self::assertSame(20, $settlement->rounding);
        self::assertSame([
            ['445710', 100040, 0],
            ['445670', 200000, 0],
            ['445660', 0, 300020],
            ['758000', 0, 20],
        ], self::lines($settlement->entry->lines));
        self::assertNull(VatSettlement::payment($form, $ca3->values, 'BQ1', '512100', new \DateTimeImmutable('2026-12-15'), 'TVA-2026-11', 'Paiement'));
    }

    /**
     * November, plus 20,00 of collected VAT entered with no base (set apart by the preparation), and a
     * return typed with 9 700 on line 08 instead of 9 720 (line 16: 10 320). Collected VAT: books
     * 10 360,00, declared 10 320, gap 40,00 = 20,00 not read + 20,00 typed otherwise. The liquidation is
     * not proposed: 20 € typed off is beyond the rounding.
     */
    public function testACadrageGap(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $entries = [...self::november(), self::entry(9, 'OD-1', [['467000', '120.00', ''], ['445710', '', '20.00'], ['467100', '', '100.00']])];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        self::assertCount(1, $reading->apart);
        $ca3 = Ca3Calculator::compute($form, $reading);
        $typed = $ca3->values;
        $typed['08'] = new Ca3Value(48600, 9700);
        $declared = $form->complete($typed);
        self::assertSame(10320, $declared[$form->role('gross_vat')]->tax);

        $checks = VatReconciliation::reconcile($form, $declared, $ca3, $reading, $entries);
        $collected = $checks[1];
        self::assertSame([1036000, 10320, 4000, 2000, 0, 2000], [$collected->accounting, $collected->declared, $collected->gap(), $collected->unread, $collected->rounding, $collected->typed]);
        self::assertFalse($collected->isOk());
        self::assertCount(2, $collected->explanations());
        self::assertTrue($checks[0]->isOk());
        self::assertSame(1, VatReconciliation::gaps($checks));

        $settlement = VatSettlement::propose($form, $declared, $reading, 'OD', new \DateTimeImmutable('2026-11-30'), 'TVA-2026-11', 'Liquidation');
        self::assertNull($settlement->entry);
        self::assertNotNull($settlement->fault);
    }

    /**
     * A 2 % cash discount granted on a sale of 14 400,00 HT (operations-2026.md, May): 288,00 on 665000 and its
     * VAT 57,60 on 445710 lower the taxable turnover; the cadrage reads 70 less 665 (review 3.9): 48 600 + 6 200
     * - 288 = 54 512,00, which the return declares, rounded to 54 512.
     */
    public function testACashDiscountLowersTheTurnover(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $entries = [...self::november(), self::entry(9, 'AV-1', [['665000', '288.00', ''], ['445710', '57.60', ''], ['411000', '', '345.60']])];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        $ca3 = Ca3Calculator::compute($form, $reading);
        $turnover = VatReconciliation::reconcile($form, $ca3->values, $ca3, $reading, $entries)[0];
        self::assertSame('Chiffre d’affaires (comptes 70, escomptes et créances irrécouvrables 665, 654)', $turnover->label);
        self::assertSame([5451200, 0, 0], [$turnover->accounting, $turnover->unread, $turnover->gap()]);
    }

    /** A van sold 7 500,00 + VAT 1 500,00 in the month: the turnover's cadrage adds its price, 54 800 + 7 500 = 62 300,00. */
    public function testAFixedAssetSoldAddsToTheTurnover(): void
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $entries = [...self::november(), self::entry(9, 'CES-I07', [['681120', '2150.00', ''], ['281820', '', '2150.00'], ['281820', '18991.67', ''], ['657000', '2508.33', ''], ['218200', '', '21500.00'], ['462000', '9000.00', ''], ['757000', '', '7500.00'], ['445710', '', '1500.00']])];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        $ca3 = Ca3Calculator::compute($form, $reading);
        [$turnover, $collected] = VatReconciliation::reconcile($form, $ca3->values, $ca3, $reading, $entries);
        self::assertSame(['Chiffre d’affaires (comptes 70, autres produits taxés)', 6230000, 0], [$turnover->label, $turnover->accounting, $turnover->gap()]);
        self::assertSame([1184000, 0], [$collected->accounting, $collected->gap()]);
    }

    /** @return list<VatEntryFact> */
    private static function november(): array
    {
        return [
            self::entry(1, 'FV-1', [['411000', '36000.00', ''], ['701000', '', '30000.00'], ['445710', '', '6000.00']]),
            self::entry(2, 'FV-2', [['411000', '22320.00', ''], ['701000', '', '18600.00'], ['445710', '', '3720.00']]),
            self::entry(3, 'FV-3', [['411000', '6820.00', ''], ['704000', '', '6200.00'], ['445710', '', '620.00']]),
            self::entry(4, 'IMMO', [['215400', '6000.00', ''], ['445620', '1200.00', ''], ['404000', '', '7200.00']]),
            self::entry(5, 'FA-1', [['601000', '20000.00', ''], ['445660', '4000.00', ''], ['401000', '', '24000.00']]),
            self::entry(6, 'FA-2', [['606100', '5920.00', ''], ['445660', '1184.00', ''], ['401000', '', '7104.00']]),
            self::entry(7, 'TVA-10', [['445710', '8000.00', ''], ['445660', '', '3000.00'], ['445510', '', '5000.00']]),
            self::entry(8, 'FV-4', [['411000', '120.00', ''], ['701000', '', '100.00'], ['445710', '', '20.00']], false),
        ];
    }

    /**
     * @param list<GridLine> $lines
     *
     * @return list<array{string, int, int}>
     */
    private static function lines(array $lines): array
    {
        return array_map(static fn (GridLine $line): array => [$line->account, $line->debit, $line->credit], $lines);
    }
}
