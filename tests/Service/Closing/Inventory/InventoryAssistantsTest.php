<?php

declare(strict_types=1);

namespace App\Tests\Service\Closing\Inventory;

use App\Service\Accounting\Entry\GridLine;
use App\Service\Closing\Inventory\Assistant\AccrualsAssistant;
use App\Service\Closing\Inventory\Assistant\ConversionAssistant;
use App\Service\Closing\Inventory\Assistant\InventoryAssistant;
use App\Service\Closing\Inventory\Assistant\LoansAssistant;
use App\Service\Closing\Inventory\Assistant\ProvisionsAssistant;
use App\Service\Closing\Inventory\Assistant\ReceivablesAssistant;
use App\Service\Closing\Inventory\Assistant\ReversalsAssistant;
use App\Service\Closing\Inventory\Assistant\SecuritiesAssistant;
use App\Service\Closing\Inventory\Assistant\StocksAssistant;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryParty;
use App\Service\Closing\Inventory\InventoryRows;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The inventory cycles' assistants (step 3.5) on cases computed by hand - most of them the
 * demonstration's December 2026 (plan, `donnees/demo/operations-2026.md` § 3.4 and
 * `immobilisations.yaml`): each test writes the lines it expects, debit and credit in cents.
 *
 * @phpstan-import-type Line from InventoryRows
 */
final class InventoryAssistantsTest extends TestCase
{
    public function testAccrualsAttachEachChargeOrProductToItsExercise(): void
    {
        $lines = [
            // Insurance 14 280,00 for 01/10/2026 - 30/09/2027: 9 months of 12 after the end, 10 710,00.
            self::line(['nature' => 'cca', 'label' => 'Assurances', 'account' => '616100', 'amount' => 1_428_000, 'from' => '2026-10-01', 'to' => '2027-09-30']),
            // Eight windows laid on 30/12 and not invoiced: 12 960,00 + VAT 2 592,00.
            self::line(['nature' => 'fae', 'label' => 'Les Tilleuls', 'account' => '704000', 'amount' => 1_296_000, 'vat' => 259_200]),
            // December's electricity: 1 640,00 + VAT 328,00.
            self::line(['nature' => 'fnp', 'label' => 'Électricité', 'account' => '606100', 'amount' => 164_000, 'vat' => 32_800]),
            // Hartmann's yearly rebate of 2 % on 6 240,00: 124,80, no VAT in the scenario.
            self::line(['nature' => 'aar', 'label' => 'Ristourne Hartmann', 'account' => '609000', 'amount' => 12_480, 'thirdParty' => 'F0004']),
            // Paid leave provided for, on the account typed.
            self::line(['nature' => 'cap', 'label' => 'Congés payés', 'account' => '641200', 'amount' => 1_915_000, 'counterpart' => '428200']),
        ];
        $assistant = new AccrualsAssistant();
        self::assertSame([], $assistant->check(self::context(), $lines));
        $computation = $assistant->compute(self::context(), $lines);

        self::assertSame([
            ['486000', '', 1_071_000, 0], ['616100', '', 0, 1_071_000],
            ['418100', '', 1_555_200, 0], ['704000', '', 0, 1_296_000], ['445870', '', 0, 259_200],
            ['606100', '', 164_000, 0], ['445860', '', 32_800, 0], ['408100', '', 0, 196_800],
            ['409800', '401HART', 12_480, 0], ['609000', '', 0, 12_480],
            ['641200', '', 1_915_000, 0], ['428200', '', 0, 1_915_000],
        ], self::lines($computation->lines));
        self::assertSame("14\u{202F}280,00 × 270 / 360 j", $computation->tables[0]->rows[0][3]);
    }

    public function testAccrualsRefuseWhatDoesNotRead(): void
    {
        $errors = (new AccrualsAssistant())->check(self::context(), [
            self::line(['nature' => 'cca', 'label' => 'Loyer', 'account' => '613200', 'amount' => 300_000, 'vat' => 60_000, 'from' => '2027-01-01', 'to' => '2027-03-31']),
            self::line(['nature' => 'aae', 'label' => 'Remise', 'account' => '601000', 'amount' => 10_000]),
        ]);

        self::assertSame(['vat', 'from'], array_keys($errors[0]));
        self::assertSame(['account', 'thirdParty'], array_keys($errors[1]));
    }

    public function testStocksCancelTheInitialStockAndRenewTheDepreciation(): void
    {
        // Raw materials opened at 40 000,00 depreciated by 1 150,00; counted 44 870,00, depreciation
        // renewed at 1 150,00; finished goods 9 300,00 with no opening; goods opened at 2 000,00 and not
        // listed: sold out.
        $context = self::context(['310000' => '40000.00', '391000' => '-1150.00', '370000' => '2000.00']);
        $lines = [
            self::line(['account' => '310000', 'final' => 4_487_000, 'impairment' => 115_000]),
            self::line(['account' => '355000', 'final' => 930_000]),
        ];
        $computation = (new StocksAssistant())->compute($context, $lines);

        self::assertSame([
            ['603100', '', 4_000_000, 0], ['310000', '', 0, 4_000_000], ['310000', '', 4_487_000, 0], ['603100', '', 0, 4_487_000],
            ['355000', '', 930_000, 0], ['713500', '', 0, 930_000],
            ['603700', '', 200_000, 0], ['370000', '', 0, 200_000],
            ['391000', '', 115_000, 0], ['781730', '', 0, 115_000], ['681730', '', 115_000, 0], ['391000', '', 0, 115_000],
        ], self::lines($computation->lines));
        self::assertSame([['account' => '310000', 'final' => 0, 'impairment' => 0], ['account' => '370000', 'final' => 0, 'impairment' => 0]], StocksAssistant::startingLines($context));
        self::assertSame(['account'], array_keys((new StocksAssistant())->check($context, [self::line(['account' => '391000'])])[0]));
    }

    /** Counted each month (step 9D.A): opened at 6 664,40, brought to 6 900,00 in November, 8 260,00 on 31/12: 1 360,00, not 1 595,60. */
    public function testStocksStartFromTheLastCountOfTheYear(): void
    {
        $context = new InventoryContext(
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            static fn (string $number): string => $number,
            ['310000' => Money::euros('6664.40')],
            stocks: ['310000' => Money::euros('6900'), '370000' => Money::zero()],
        );
        $computation = (new StocksAssistant())->compute($context, [self::line(['account' => '310000', 'final' => 826_000])]);

        self::assertSame([
            ['603100', '', 690_000, 0], ['310000', '', 0, 690_000], ['310000', '', 826_000, 0], ['603100', '', 0, 826_000],
        ], self::lines($computation->lines));
        self::assertStringContainsString("310000 : 6\u{202F}900,00 €", $computation->notes[0]);
    }

    public function testReceivablesInDoubtAreTransferredAndDepreciatedOnTheirAmountExcludingVat(): void
    {
        $lines = [
            // Rivoire: 18 432,60 at 20 % → 15 360,50 excluding VAT, half of it 7 680,25.
            self::line(['thirdParty' => 'C0009', 'status' => 'doubtful', 'amount' => 1_843_260, 'rate' => '20', 'loss' => 5_000]),
            // Already doubtful, 2 400,00 at 20 % → 2 000,00; 25 % → 500,00 needed, 800,00 held: 300,00 back.
            self::line(['thirdParty' => 'C0011', 'status' => 'doubtful', 'amount' => 240_000, 'rate' => '20', 'already' => true, 'loss' => 2_500, 'previous' => 80_000]),
            // Lost, already doubtful: 1 200,00 → 1 000,00 lost and 200,00 of VAT back; its 300,00 written back.
            self::line(['thirdParty' => 'C0014', 'status' => 'lost', 'amount' => 120_000, 'rate' => '20', 'already' => true, 'previous' => 30_000]),
        ];
        $computation = (new ReceivablesAssistant())->compute(self::context(), $lines);

        self::assertSame([
            ['416000', '411RIVO', 1_843_260, 0], ['411RIVO', '', 0, 1_843_260], ['681740', '', 768_025, 0], ['491000', '', 0, 768_025],
            ['491000', '', 30_000, 0], ['781740', '', 0, 30_000],
            ['654000', '', 100_000, 0], ['445710', '', 20_000, 0], ['416000', '411TISS', 0, 120_000], ['491000', '', 30_000, 0], ['781740', '', 0, 30_000],
        ], self::lines($computation->lines));
        self::assertSame(['thirdParty'], array_keys((new ReceivablesAssistant())->check(self::context(), [self::line(['thirdParty' => 'F0004', 'amount' => 100])])[0]));
    }

    public function testSecuritiesAreDepreciatedOnALatentLossOnly(): void
    {
        $lines = [
            // Shares bought 10 000,00, worth 8 500,00, 500,00 held: 1 000,00 more.
            self::line(['label' => 'Actions', 'account' => '503000', 'cost' => 1_000_000, 'value' => 850_000, 'previous' => 50_000]),
            // Other securities bought 5 000,00, worth 6 000,00: the 200,00 held go back, no gain.
            self::line(['label' => 'Parts', 'account' => '271000', 'cost' => 500_000, 'value' => 600_000, 'previous' => 20_000]),
        ];
        $computation = (new SecuritiesAssistant())->compute(self::context(), $lines);

        self::assertSame([
            ['686650', '', 100_000, 0], ['590300', '', 0, 100_000],
            ['297100', '', 20_000, 0], ['786620', '', 0, 20_000],
        ], self::lines($computation->lines));
    }

    public function testProvisionsMoveByTheirDifference(): void
    {
        $computation = (new ProvisionsAssistant())->compute(self::context(), [
            self::line(['label' => 'Litige Bayle', 'nature' => '151100', 'needed' => 500_000]),
            self::line(['label' => 'Garanties', 'nature' => '151200', 'needed' => 100_000, 'previous' => 300_000]),
        ]);

        self::assertSame([
            ['681500', '', 500_000, 0], ['151100', '', 0, 500_000],
            ['151200', '', 200_000, 0], ['781500', '', 0, 200_000],
        ], self::lines($computation->lines));
    }

    public function testConversionDifferencesAndTheProvisionForExchangeLoss(): void
    {
        // A receivable booked 9 000,00 for 10 000 USD, worth 8 600,00 at 0,86: a latent loss of 400,00.
        // A debt booked 5 000,00 for 6 000 USD, worth 4 800,00 at 0,80: a latent gain of 200,00.
        // 1515 opened at 100,00: 300,00 more.
        $computation = (new ConversionAssistant())->compute(self::context(['151500' => '-100.00']), [
            self::line(['label' => 'Facture USA', 'side' => 'receivable', 'thirdParty' => 'C0009', 'booked' => 900_000, 'units' => '10000', 'rate' => '0.86']),
            self::line(['label' => 'Facture Canada', 'side' => 'debt', 'thirdParty' => 'F0004', 'booked' => 500_000, 'units' => '6000', 'rate' => '0.8']),
        ]);

        self::assertSame([
            ['476000', '', 40_000, 0], ['411RIVO', '', 0, 40_000],
            ['401HART', '', 20_000, 0], ['477000', '', 0, 20_000],
            ['686500', '', 30_000, 0], ['151500', '', 0, 30_000],
        ], self::lines($computation->lines));
    }

    public function testLoansAccrueTheRunningInterestAndSplitTheCapitalOwed(): void
    {
        $lines = [
            // E0001: 40 000,00 at 4,10 %, released 30/06/2023, 60 monthly instalments of 738,47 at each
            // month's end. At 31/12/2026: 12 870,52 owed, 8 492,38 of it in 2027, nothing accrued.
            self::line(['label' => 'E0001', 'account' => '164100', 'capital' => 4_000_000, 'rate' => 410, 'start' => '2023-06-30', 'months' => '1', 'periods' => 60, 'mode' => 'annuity']),
            // E0002: 70 000,00 at 3,60 %, released 10/03/2026, 84 monthly instalments of 943,98 on the 10th.
            // At 31/12/2026: 63 314,35 owed, 9 199,26 of it in 2027; the instalment of 10/01/2027
            // carries 189,94 of interest, 20 days of 30 elapsed: 126,63.
            self::line(['label' => 'E0002', 'account' => '164200', 'capital' => 7_000_000, 'rate' => 360, 'start' => '2026-03-10', 'months' => '1', 'periods' => 84, 'mode' => 'annuity']),
        ];
        $positions = LoansAssistant::positions($lines, new \DateTimeImmutable('2026-12-31'));

        self::assertSame(73_847, $positions[0][1]->rows[0]->payment->cents);
        self::assertSame(1_287_052, $positions[0][2]->owed->cents);
        self::assertSame(849_238, $positions[0][2]->withinYear->cents);
        self::assertSame(0, $positions[0][2]->accrued->cents);
        self::assertSame(94_398, $positions[1][1]->rows[0]->payment->cents);
        self::assertSame(21_000, $positions[1][1]->rows[0]->interest->cents);
        self::assertSame(6_331_435, $positions[1][2]->owed->cents);
        self::assertSame(919_926, $positions[1][2]->withinYear->cents);
        self::assertSame(18_994, $positions[1][2]->periodInterest->cents);
        self::assertSame([20, 30], [$positions[1][2]->elapsedDays, $positions[1][2]->periodDays]);
        self::assertSame(12_663, $positions[1][2]->accrued->cents);

        $computation = (new LoansAssistant())->compute(self::context(), $lines);
        self::assertSame([['661160', '', 12_663, 0], ['168800', '', 0, 12_663]], self::lines($computation->lines));
        self::assertCount(3, $computation->tables);
        self::assertTrue($computation->tables[1]->folded);
    }

    public function testReversalsWriteThePreviousAccrualsBackExceptTheProvision(): void
    {
        $previous = [
            ['document' => 'INV-REG-2025', 'line' => new GridLine('486000', '', '', 1_071_000, 0)],
            ['document' => 'INV-REG-2025', 'line' => new GridLine('616100', '', '', 0, 1_071_000)],
            ['document' => 'INV-ECV-2025', 'line' => new GridLine('476000', '', '', 40_000, 0)],
            ['document' => 'INV-ECV-2025', 'line' => new GridLine('411RIVO', '', '', 0, 40_000)],
            ['document' => 'INV-ECV-2025', 'line' => new GridLine('686500', '', '', 30_000, 0)],
            ['document' => 'INV-ECV-2025', 'line' => new GridLine('151500', '', '', 0, 30_000)],
        ];
        $context = new InventoryContext(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), static fn (string $number): string => $number, previousLines: $previous);
        $computation = (new ReversalsAssistant())->compute($context, []);

        self::assertSame([
            ['486000', '', 0, 1_071_000], ['616100', '', 1_071_000, 0],
            ['476000', '', 0, 40_000], ['411RIVO', '', 40_000, 0],
        ], self::lines($computation->lines));
    }

    public function testEveryAssistantComputesNothingFromNothing(): void
    {
        foreach ([new AccrualsAssistant(), new StocksAssistant(), new ReceivablesAssistant(), new SecuritiesAssistant(), new ProvisionsAssistant(), new ConversionAssistant(), new LoansAssistant(), new ReversalsAssistant()] as $assistant) {
            /* @var InventoryAssistant $assistant */
            self::assertTrue($assistant->compute(self::context(), [])->isEmpty(), $assistant->kind()->value);
        }
    }

    /**
     * @param array<string, string|int|bool> $values
     *
     * @return Line
     */
    private static function line(array $values): array
    {
        return $values;
    }

    /** @param array<array-key, string> $opening by account, in euros */
    private static function context(array $opening = []): InventoryContext
    {
        $parties = [
            'C0009' => new InventoryParty('C0009', 'Agencements Rivoire SAS', '411000', '411RIVO', true, false),
            'C0011' => new InventoryParty('C0011', 'Charpente Bayle et Fils', '411000', '411BAYL', true, false),
            'C0014' => new InventoryParty('C0014', 'Atelier d’architecture Tissot', '411000', '411TISS', true, false),
            'F0004' => new InventoryParty('F0004', 'Quincaillerie Hartmann', '401000', '401HART', false, true),
        ];

        return new InventoryContext(
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            static fn (string $number): string => $number,
            array_map(static fn (string $euros): Money => Money::euros($euros), $opening),
            static fn (string $code): ?InventoryParty => $parties[$code] ?? null,
            ['20', '10', '5.5', '2.1'],
        );
    }

    /**
     * @param list<GridLine> $lines
     *
     * @return list<array{0: string, 1: string, 2: int, 3: int}>
     */
    private static function lines(array $lines): array
    {
        return array_map(static fn (GridLine $line): array => [$line->account, $line->thirdParty, $line->debit, $line->credit], $lines);
    }
}
