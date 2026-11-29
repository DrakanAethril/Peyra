<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance;

use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Finance\Analysis\FunctionalBalanceSheet;
use App\Service\Finance\Analysis\FunctionalMass;
use App\Service\Finance\Analysis\FunctionalResult;
use App\Service\Finance\Analysis\ManagementAnalysis;
use App\Service\Finance\Analysis\Retreatments;
use App\Service\Finance\Analysis\StatementFigures;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The financial analysis as pure functions (step 5.4a), on a trial balance written by hand under the
 * PCG 2026 - every expected figure worked out apart, in the comments.
 */
final class FinancialAnalysisTest extends TestCase
{
    public function testTheManagementBalancesOfThePcg(): void
    {
        $result = ManagementAnalysis::compute(self::figures(), Retreatments::none());

        // MC 70 000 - (40 000 - 1 000) = 31 000; PE 5 000; VA 31 000 + 5 000 - 4 000 (612, 613, 621) = 32 000;
        // EBE 32 000 + 1 000 (741) - 900 - 16 000 = 16 100; REX 16 100 + 400 (747) + 250 + 1 500 + 150 - 3 200 - 1 000 - 100 = 14 100;
        // RCAI 14 100 + 80 - 600 = 13 580; RX 300 - 50 = 250; RN 13 580 + 250 - 1 500 = 12 330; PVMV 1 500 - 1 000 = 500.
        self::assertSame(['sig.MC' => 3_100_000, 'sig.PE' => 500_000, 'sig.VAJ' => 3_200_000, 'sig.EBE' => 1_610_000, 'sig.REX' => 1_410_000, 'sig.RCAI' => 1_358_000, 'sig.RX' => 25_000, 'sig.RN' => 1_233_000, 'sig.PVMV' => 50_000], self::cents(array_filter($result->cells(), static fn (string $cell): bool => str_starts_with($cell, 'sig.'), \ARRAY_FILTER_USE_KEY)));
    }

    public function testTheCafAgreesBothWays(): void
    {
        $result = ManagementAnalysis::compute(self::figures(), Retreatments::none());

        // From the EBE: 16 100 + 150 (758) - 100 (658) + 80 (768) - 600 (661) + 300 (778) - 50 (671) - 1 500 (695) = 14 380.
        // From the result: 12 330 + 3 200 (6811, 6817) - 250 (781) + 1 000 (657) - 1 500 (757) - 400 (747) = 14 380.
        self::assertSame(1_438_000, $result->cafFromEbe->jsonSerialize());
        self::assertSame(1_438_000, $result->cafFromResult->jsonSerialize());
        self::assertTrue($result->cafAgrees());
        self::assertSame(-150_000, $result->subtractive[10]->amount->jsonSerialize(), 'the income tax is subtracted');
        self::assertSame(-40_000, $result->additive[5]->amount->jsonSerialize(), 'the share of the investment subsidy is subtracted');
    }

    public function testTheRetreatedBalancesAndTheSharingOfTheValueAdded(): void
    {
        $result = ManagementAnalysis::compute(self::figures(), self::retreatments());
        $cells = self::cents($result->cells());

        // VA 32 000 + 800 + 1 200 = 34 000; EBE 16 100 + 1 200 = 17 300; REX 14 100 + (1 200 - 900) = 14 400; RCAI unchanged 13 580.
        self::assertSame([3_400_000, 1_730_000, 1_440_000, 1_358_000], [$cells['retreated.VA'], $cells['retreated.EBE'], $cells['retreated.REX'], $cells['retreated.RCAI']]);
        // Staff costs 16 000 + 800 = 16 800; financial charges 600 + 300 = 900.
        self::assertSame(1_680_000, $result->retreated[2]->retreated->jsonSerialize());
        self::assertSame(90_000, $result->retreated[6]->retreated->jsonSerialize());

        // The PCG value added, 32 000: staff 16 000 (50 %), the State 900 - 1 000 = -100 (-0,3125 → -0,31 %),
        // lenders 600 (1,875 → 1,88 %), the company and its partners 32 000 - 16 000 + 100 - 600 = 15 500 (48,4375 → 48,44 %).
        self::assertSame([1_600_000, -10_000, 60_000, 1_550_000], [$cells['va.personnel'], $cells['va.state'], $cells['va.lenders'], $cells['va.company']]);
        self::assertSame([5000, -31, 188, 4844], [$cells['va.personnel.share'], $cells['va.state.share'], $cells['va.lenders.share'], $cells['va.company.share']]);
    }

    public function testTheFunctionalBalanceSheet(): void
    {
        $result = FunctionalBalanceSheet::compute(self::figures(), self::retreatments());

        // Stable uses: equipment 30 000 gross + the lease's original value 6 000 = 36 000.
        // Own resources: capital 10 000, reserve 1 000, result 12 330, subsidy 2 000, provision 500, depreciation
        // 6 000 + 200, the lease's depreciation 2 700 = 34 730. Financial debts: loan 20 000 + lease 6 000 - 2 700 = 23 300.
        // Operating assets: goods 5 000, customers 8 000, VAT to deduct 500, prepaid 100, discounted bills 1 500 = 15 100.
        // Outside operations: receivable on a disposal 700. Active cash: securities 400 + bank 15 030 = 15 430.
        // Operating liabilities: suppliers 4 000, VAT due 1 200 = 5 200. Outside: fixed-asset supplier 1 500 +
        // income tax 300 = 1 800. Passive cash: overdraft 700 + discounted bills 1 500 = 2 200.
        self::assertSame(['functional.ES' => 3_600_000, 'functional.ACE' => 1_510_000, 'functional.ACHE' => 70_000, 'functional.TA' => 1_543_000, 'functional.RP' => 3_473_000, 'functional.DF' => 2_330_000, 'functional.PCE' => 520_000, 'functional.PCHE' => 180_000, 'functional.TP' => 220_000, 'functional.RS' => 5_803_000, 'functional.FRNG' => 2_203_000, 'functional.BFRE' => 990_000, 'functional.BFRHE' => -110_000, 'functional.BFR' => 880_000, 'functional.TN' => 1_323_000], self::cents($result->cells()));
        self::assertIdentities($result);
        self::assertSame(6_723_000, $result->uses()->jsonSerialize());
    }

    public function testTheVatOnFixedAssetsIsOutsideOperations(): void
    {
        // Review 5.8: 600 of VAT on a machine (445620), paid from the bank (512100 15 030 - 600 = 14 430): a receivable
        // outside operations, as the BTS CG textbooks have it. Outside operations 700 + 600 = 1 300; operating assets
        // unchanged at 15 100; active cash 400 + 14 430 = 14 830; BFRHE 1 300 - 1 800 = -500; FRNG unchanged.
        $balance = array_map(static fn (AccountAmount $account): AccountAmount => '512100' === $account->number ? self::account('512100', '14430.00') : $account, self::balance());
        $balance[] = self::account('445620', '600.00');
        $report = FinancialStatements::compute(self::layout(), $balance);
        self::assertTrue($report->isBalanced());
        $result = FunctionalBalanceSheet::compute(StatementFigures::of($report), self::retreatments());

        $cells = self::cents($result->cells());
        self::assertSame([1_510_000, 130_000, 1_483_000, 2_203_000, 990_000, -50_000], [$cells['functional.ACE'], $cells['functional.ACHE'], $cells['functional.TA'], $cells['functional.FRNG'], $cells['functional.BFRE'], $cells['functional.BFRHE']]);
        self::assertIdentities($result);
    }

    public function testWithoutRetreatmentsTheUsesAreTheGrossAssets(): void
    {
        $result = FunctionalBalanceSheet::compute(self::figures(), Retreatments::none());

        // Gross assets: 30 000 + 5 000 + 8 000 + 500 + 700 + 100 + 400 + 15 030 = 59 730 = the net 53 530 + depreciation 6 200.
        self::assertSame(5_973_000, $result->uses()->jsonSerialize());
        self::assertIdentities($result);
        self::assertSame(2_203_000, $result->workingCapital()->jsonSerialize(), 'the lease moves stable uses and resources alike');
    }

    public function testUncalledCapitalAndRedemptionPremiumsAreDeducted(): void
    {
        // Capital 20 000 of which 5 000 not called (109); a bond loan 10 000 with a premium of 400 (169); a machine 24 600, bank 400.
        $figures = StatementFigures::of(FinancialStatements::compute(self::layout(), [
            self::account('101300', '-15000.00'), self::account('101100', '-5000.00'), self::account('109000', '5000.00'),
            self::account('163000', '-10000.00'), self::account('169000', '400.00'), self::account('215400', '24600.00'),
            self::account('512100', '400.00'), self::account('512200', '-400.00'),
        ]));
        $result = FunctionalBalanceSheet::compute($figures, Retreatments::none());

        // Own resources 20 000 - 5 000 = 15 000; financial debts 10 000 - 400 = 9 600; stable uses 24 600: FRNG 0;
        // active cash 400, passive 400: TN 0.
        self::assertSame([1_500_000, 960_000, 2_460_000, 0, 0], [$result->total(FunctionalMass::OwnResources)->jsonSerialize(), $result->total(FunctionalMass::FinancialDebts)->jsonSerialize(), $result->total(FunctionalMass::StableUses)->jsonSerialize(), $result->workingCapital()->jsonSerialize(), $result->netCash()->jsonSerialize()]);
        self::assertIdentities($result);
    }

    private static function assertIdentities(FunctionalResult $result): void
    {
        self::assertTrue($result->gap->isZero());
        self::assertTrue($result->isBalanced(), 'the functional balance sheet balances');
        self::assertSame($result->netCash()->jsonSerialize(), $result->workingCapital()->minus($result->requirement())->jsonSerialize(), 'FRNG - BFR = TN');
    }

    private static function retreatments(): Retreatments
    {
        return new Retreatments(Money::euros('800.00'), Money::euros('1200.00'), Money::euros('900.00'), Money::euros('6000.00'), Money::euros('2700.00'), Money::euros('1500.00'));
    }

    private static function figures(): StatementFigures
    {
        $report = FinancialStatements::compute(self::layout(), self::balance());
        self::assertTrue($report->isBalanced());

        return StatementFigures::of($report);
    }

    private static function layout(): \App\Service\Closing\Statements\StatementLayout
    {
        return StatementLayouts::parse(\dirname(__DIR__, 3).'/fixtures/accounting/financial-statements/pcg-2026.yaml');
    }

    /** @return list<AccountAmount> balanced: the balance sheet's accounts 12 330 in debit, the income statement's 12 330 in credit */
    private static function balance(): array
    {
        $accounts = [
            '101300' => '-10000.00', '106100' => '-1000.00', '131000' => '-2000.00', '151100' => '-500.00', '164000' => '-20000.00',
            '215400' => '30000.00', '281540' => '-6000.00', '370000' => '5000.00', '397000' => '-200.00',
            '401000' => '-4000.00', '404000' => '-1500.00', '411000' => '8000.00', '444000' => '-300.00', '445660' => '500.00',
            '445710' => '-1200.00', '462000' => '700.00', '486000' => '100.00', '503000' => '400.00', '512100' => '15030.00', '512200' => '-700.00',
            '607000' => '40000.00', '603700' => '-1000.00', '612200' => '1200.00', '613200' => '2000.00', '621100' => '800.00',
            '635110' => '900.00', '641100' => '12000.00', '645100' => '4000.00', '658000' => '100.00', '681120' => '3000.00',
            '681730' => '200.00', '661100' => '600.00', '671200' => '50.00', '657000' => '1000.00', '695000' => '1500.00',
            '707000' => '-70000.00', '706000' => '-5000.00', '741000' => '-1000.00', '747000' => '-400.00', '757000' => '-1500.00',
            '758000' => '-150.00', '768000' => '-80.00', '778000' => '-300.00', '781500' => '-250.00',
        ];

        return array_map(static fn (string $number, string $balance): AccountAmount => self::account($number, $balance), array_map('strval', array_keys($accounts)), array_values($accounts));
    }

    private static function account(string $number, string $balance): AccountAmount
    {
        return new AccountAmount($number, 'Compte '.$number, Money::euros($balance));
    }

    /**
     * @param array<string, Money> $cells
     *
     * @return array<string, int>
     */
    private static function cents(array $cells): array
    {
        return array_map(static fn (Money $money): int => $money->jsonSerialize(), $cells);
    }
}
