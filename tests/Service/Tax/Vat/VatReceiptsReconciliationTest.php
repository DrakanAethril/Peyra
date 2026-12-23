<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Vat;

use App\Service\Tax\Vat\Ca3Calculator;
use App\Service\Tax\Vat\Ca3Form;
use App\Service\Tax\Vat\Ca3Value;
use App\Service\Tax\Vat\VatCheck;
use App\Service\Tax\Vat\VatEntryFact;
use App\Service\Tax\Vat\VatEntryReading;
use App\Service\Tax\Vat\VatReconciliation;
use PHPUnit\Framework\TestCase;

/**
 * The cadrage of a company that pays its VAT on receipts (step 11.2b): the turnover of accounts 70 is
 * what was billed, the return declares what was collected. Every month here is worked out by hand:
 *
 * - billed in the month, its VAT waiting on 445800: 10 000,00 (FV-1, a customer's retention of 5 % on
 *   411700), 4 000,00 (FV-2);
 * - a credit note of 1 000,00 on FV-2, its VAT taken back on 445800;
 * - a service to a business in Belgium, 6 500,00 without VAT, declared line E2 when billed;
 * - collected on invoices of before: 8 000,00 and 2 500,50 (VAT 1 600,00 and 500,10);
 * - a rejected direct debit of 300,00 (VAT 60,00) goes back to 445800;
 * - an advance of 700,00 (VAT 140,00), taxed when received;
 * - 12 000,00 deferred of the year before taken back from 487000: revenue, no VAT.
 *
 * Accounts 70: 10 000 + 4 000 - 1 000 + 6 500 + 12 000 = 31 500,00. Due: 6 500 + 8 000 + 2 500,50 - 300
 * + 700 = 17 400,50, declared 6 500 + 10 901 (10 900,50 rounded) = 17 401.
 */
final class VatReceiptsReconciliationTest extends TestCase
{
    use VatFixture;

    public function testARightReturnIsRight(): void
    {
        $turnover = self::turnover(self::month());

        self::assertSame([1740050, 17401, 0, -50, 0], [$turnover->accounting, $turnover->declared, $turnover->unread, $turnover->rounding, $turnover->typed]);
        self::assertTrue($turnover->isOk());
        self::assertSame('Chiffre d’affaires (comptes 70, ramenés aux encaissements)', $turnover->label);
        self::assertSame([
            'Comptes 70 du mois' => 3150000,
            'Facturé, TVA en attente d’encaissement (445800)' => -1300000,
            'Régularisations sans TVA (487, 418, 4198)' => -1200000,
            'Encaissé, TVA devenue exigible (445710)' => 1020050,
            'Acomptes (4191)' => 70000,
        ], self::steps($turnover));
        self::assertSame($turnover->accounting, array_sum(self::steps($turnover)));
        self::assertSame(["Arrondi à l’euro des lignes de la déclaration : −\u{00A0}0,50 €."], $turnover->explanations());
    }

    /** The receipts forgotten: line A1 left at 0, or the invoices declared when billed (13 000) instead of the receipts. */
    public function testABaseForgottenOrWrongIsSignalled(): void
    {
        $forgotten = self::turnover(self::month(), ['A1' => new Ca3Value(0, null)]);
        self::assertSame([0, 1090100], [$forgotten->unread, $forgotten->typed]);
        self::assertFalse($forgotten->isOk());

        $billed = self::turnover(self::month(), ['A1' => new Ca3Value(13000, null)]);
        self::assertSame(-209900, $billed->typed);
        self::assertFalse($billed->isOk());

        $foreign = self::turnover(self::month(), ['E2' => new Ca3Value(null, null)]);
        self::assertSame(650000, $foreign->typed);
        self::assertFalse($foreign->isOk());
    }

    /** A receipt left out of the return: 2 500,50 of base not taken up, line A1 typed at 8 400 instead of 10 901. */
    public function testAReceiptNotTakenUpIsSignalled(): void
    {
        $turnover = self::turnover(self::month(), ['A1' => new Ca3Value(8400, null)]);
        self::assertSame(250100, $turnover->typed);
        self::assertFalse($turnover->isOk());
        self::assertSame([], $turnover->documents);
    }

    /** A receipt typed bank against customer, its invoice's VAT left on 445800: 1 500,00 of base (VAT 300,00) due and in no line. */
    public function testAReceiptWhoseVatStaysWaitingIsSignalledAndNamed(): void
    {
        $receipt = self::entry(30, 'BQ-30', [['512100', '1800.00', ''], ['411000', '', '1800.00', 'FR']], true, [], [150000, 30000]);
        $entries = [...self::month(), $receipt];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        self::assertSame([['BQ-30', 'Encaissement dont la TVA est restée au 445800 : elle est due et n’est pas virée au 445710', 30000]], array_map(static fn ($a): array => [$a->document, $a->reason, $a->tax], $reading->apart));

        $turnover = self::turnover($entries);
        self::assertSame([150000, ['BQ-30']], [$turnover->unread, $turnover->documents]);
        self::assertFalse($turnover->isOk());
        self::assertStringContainsString('BQ-30', implode(' ', $turnover->explanations()));
        self::assertSame(150000, self::steps($turnover)['Encaissé, TVA restée en attente (445800)']);
    }

    /** Goods are taxed on delivery whatever the company's regime: an invoice of goods on 445800 is declared nowhere. */
    public function testGoodsWhoseVatWaitsAreSignalled(): void
    {
        $goods = self::entry(31, 'FV-31', [['411000', '2400.00', '', 'FR'], ['707000', '', '2000.00'], ['445800', '', '400.00']]);
        $turnover = self::turnover([...self::month(), $goods]);
        self::assertSame([200000, ['FV-31']], [$turnover->unread, $turnover->documents]);
        self::assertFalse($turnover->isOk());
    }

    /** A company on debits: a service billed with its VAT on 445800 is a base left out of the return. */
    public function testAServiceOnReceiptsOfACompanyOnDebitsIsSignalled(): void
    {
        $entries = [self::entry(32, 'FV-32', [['411000', '2400.00', '', 'FR'], ['706000', '', '2000.00'], ['445800', '', '400.00']])];
        $turnover = self::turnover($entries, [], true);
        self::assertSame([200000, 200000, ['FV-32']], [$turnover->accounting, $turnover->unread, $turnover->documents]);
        self::assertFalse($turnover->isOk());
        self::assertTrue(self::turnover($entries)->isOk());
    }

    /** A sale to a French customer with no VAT at all stays signalled, in either regime. */
    public function testASaleWithoutVatIsSignalled(): void
    {
        $turnover = self::turnover([...self::month(), self::entry(33, 'FV-33', [['411000', '900.00', '', 'FR'], ['706000', '', '900.00']])]);
        self::assertSame([90000, ['FV-33']], [$turnover->unread, $turnover->documents]);
    }

    /**
     * The cut-off entries of the closing have no VAT to declare in either regime: 14 000 deferred to the next
     * year, 12 960 to bill (its VAT on 445870), a credit note to come of 500 - and their reversals.
     */
    public function testTheCutOffEntriesDeclareNothing(): void
    {
        $entries = [
            self::entry(1, 'FV-1', [['411000', '12000.00', '', 'FR'], ['701000', '', '10000.00'], ['445710', '', '2000.00']]),
            self::entry(40, 'PCA', [['706100', '14000.00', ''], ['487000', '', '14000.00']]),
            self::entry(41, 'FAE', [['418100', '15552.00', '', 'FR'], ['704000', '', '12960.00'], ['445870', '', '2592.00']]),
            self::entry(42, 'AAE', [['709000', '500.00', ''], ['445870', '100.00', ''], ['419800', '', '600.00', 'FR']]),
        ];
        $reading = VatEntryReading::read($entries, self::rates(), self::eu());
        self::assertSame([], $reading->apart);
        $turnover = self::turnover($entries);
        self::assertSame([1000000, 10000, 0], [$turnover->accounting, $turnover->declared, $turnover->gap()]);
        self::assertSame('Chiffre d’affaires (comptes 70, hors régularisations)', $turnover->label);
    }

    /**
     * An advance taken back on the final invoice (the shape the sales module writes): the invoice of 10 000,00 less
     * the advance of 500,00 declares 9 500,00 on debits; on receipts it takes back the 500,00 declared with the
     * advance, the invoice's whole VAT waiting for its payment.
     */
    public function testAnAdvanceTakenBackOnItsInvoice(): void
    {
        $debits = self::turnover([self::entry(1, 'FV-1', [['411000', '11400.00', '', 'FR'], ['419100', '500.00', '', 'FR'], ['445710', '100.00', ''], ['701000', '', '10000.00'], ['445710', '', '2000.00']])]);
        self::assertSame([950000, 9500, true], [$debits->accounting, $debits->declared, $debits->isOk()]);

        $receipts = self::turnover([
            ...self::month(),
            self::entry(2, 'FV-50', [['411000', '11400.00', '', 'FR'], ['419100', '500.00', '', 'FR'], ['445710', '100.00', ''], ['706000', '', '10000.00'], ['445800', '', '2000.00']]),
        ]);
        self::assertSame([1690050, true], [$receipts->accounting, $receipts->isOk()]);
    }

    /** A bad debt written off before it was ever paid gives its waiting VAT back: nothing to declare. */
    public function testABadDebtOnReceiptsDeclaresNothing(): void
    {
        $turnover = self::turnover([...self::month(), self::entry(60, 'JUG', [['654000', '1370.00', ''], ['445800', '274.00', ''], ['416000', '', '1644.00', 'FR']])]);
        self::assertSame([1740050, true], [$turnover->accounting, $turnover->isOk()]);
    }

    /** What a student reads where the tool's calculation is hidden: that there is a gap and where to look, no amount. */
    public function testTheHintsCarryNoFigure(): void
    {
        $typed = self::turnover(self::month(), ['A1' => new Ca3Value(8400, null)]);
        $unread = self::turnover([...self::month(), self::entry(33, 'FV-33', [['411000', '900.00', '', 'FR'], ['706000', '', '900.00']])]);
        self::assertCount(1, $typed->hints());
        self::assertCount(1, $unread->hints());
        self::assertStringContainsString('FV-33', $unread->hints()[0]);
        self::assertSame('Votre déclaration ne suit pas les écritures du mois : relisez les lignes A1, F2, E1, E2, puis les comptes 70, la TVA qui attend au 445800, celle que les encaissements ont virée au 445710, les acomptes (4191) et les régularisations sans TVA (487, 418, 4198).', $typed->hints()[0]);
        $debits = self::turnover([self::entry(1, 'FV-1', [['411000', '12000.00', '', 'FR'], ['701000', '', '10000.00'], ['445710', '', '2000.00']])], ['A1' => new Ca3Value(9000, null)]);
        self::assertSame('Votre déclaration ne suit pas les écritures du mois : relisez les lignes A1, F2, E1, E2, puis les comptes 70.', $debits->hints()[0], 'It names only what the month holds.');
        foreach ([...$typed->hints(), ...$unread->hints()] as $hint) {
            self::assertStringNotContainsString('€', $hint);
            self::assertDoesNotMatchRegularExpression('/\d,\d\d(?!\d)/', $hint);
        }
    }

    /** @return list<VatEntryFact> */
    private static function month(): array
    {
        return [
            self::entry(1, 'FV-1', [['411000', '11400.00', '', 'FR'], ['411700', '600.00', '', 'FR'], ['706100', '', '10000.00'], ['445800', '', '2000.00']]),
            self::entry(2, 'FV-2', [['411000', '4800.00', '', 'FR'], ['706200', '', '4000.00'], ['445800', '', '800.00']]),
            self::entry(3, 'AV-1', [['706200', '1000.00', ''], ['445800', '200.00', ''], ['411000', '', '1200.00', 'FR']]),
            self::entry(4, 'FV-3', [['411000', '6500.00', '', 'BE'], ['706300', '', '6500.00']]),
            self::entry(5, 'BQ-1', [['512100', '9600.00', ''], ['411000', '', '9600.00', 'FR'], ['445800', '1600.00', ''], ['445710', '', '1600.00']], true, ['normal']),
            self::entry(6, 'BQ-2', [['512100', '3000.60', ''], ['411000', '', '3000.60', 'FR'], ['445800', '500.10', ''], ['445710', '', '500.10']], true, ['normal']),
            self::entry(7, 'REJ', [['411000', '360.00', '', 'FR'], ['512100', '', '360.00'], ['445710', '60.00', ''], ['445800', '', '60.00']]),
            self::entry(8, 'AC-1', [['512100', '840.00', ''], ['419100', '', '700.00', 'FR'], ['445710', '', '140.00']]),
            self::entry(9, 'EXT-PCA', [['487000', '12000.00', ''], ['706100', '', '12000.00']]),
        ];
    }

    /**
     * @param list<VatEntryFact>      $entries
     * @param array<string, Ca3Value> $typed   the lines typed otherwise than computed
     */
    private static function turnover(array $entries, array $typed = [], bool $servicesOnDebits = false): VatCheck
    {
        $form = Ca3Form::of(self::regulatoryOn('2026-11-30'));
        $reading = VatEntryReading::read($entries, self::rates(), self::eu(), servicesOnDebits: $servicesOnDebits);
        $ca3 = Ca3Calculator::compute($form, $reading);
        $declared = $form->complete(array_replace($ca3->values, $typed));

        return VatReconciliation::reconcile($form, $declared, $ca3, $reading, $entries)[0];
    }

    /** @return array<string, int> */
    private static function steps(VatCheck $check): array
    {
        $steps = [];
        foreach ($check->steps as $step) {
            $steps[$step['label']] = $step['amount'];
        }

        return $steps;
    }
}
