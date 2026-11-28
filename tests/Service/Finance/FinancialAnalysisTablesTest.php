<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance;

use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Finance\Analysis\FinancialRatios;
use App\Service\Finance\Analysis\FunctionalBalanceSheet;
use App\Service\Finance\Analysis\FundingTable;
use App\Service\Finance\Analysis\ManagementAnalysis;
use App\Service\Finance\Analysis\Ratio;
use App\Service\Finance\Analysis\Retreatments;
use App\Service\Finance\Analysis\StatementFigures;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * Ratios, funding table and cash flows as pure functions (step 5.4b), on the trial balance of
 * FinancialAnalysisTest (exercise N, result 12 330, CAF 14 380) and a previous balance sheet written by
 * hand - every expected figure worked out apart, in the comments.
 */
final class FinancialAnalysisTablesTest extends TestCase
{
    public function testTheFundingTableAndItsIdentity(): void
    {
        [$now, $before] = self::exercises();
        $funding = FundingTable::compute($now, $before, ManagementAnalysis::compute($now, Retreatments::none())->cafFromResult);

        // Dividends: result before 1 600 + result 12 330 - result now 12 330 - reserves (1 000 - 400) = 1 000.
        // Provisions and depreciation: now 500 + 6 000 + 200 = 6 700, before 300 + 4 000 + 100 = 4 400: +2 300.
        // Acquisitions: stable uses 30 000 - 26 000 + book value sold 1 000 + charged 3 200 - written back 250 - 2 300 = 5 650.
        // Loan 20 000 against 24 000: a repayment of 4 000. Subsidy 2 000 - 2 400 + 747 400 = 0. Capital unchanged.
        self::assertSame([100_000, 565_000, 0, 400_000], self::amounts($funding->uses));
        // CAF 14 380, disposals 1 500.
        self::assertSame([1_438_000, 150_000, 0, 0, 0], self::amounts($funding->resources));
        self::assertSame(1_065_000, $funding->usesTotal->jsonSerialize());
        self::assertSame(1_588_000, $funding->resourcesTotal->jsonSerialize());
        // FRNG before: own resources 10 000 + 400 + 1 600 + 2 400 + 300 + 4 100 = 18 800, loan 24 000, uses 26 000: 16 800.
        // FRNG now, without retreatment: 32 030 + 20 000 - 30 000 = 22 030. Change 5 230 = 15 880 - 10 650.
        self::assertSame(1_680_000, $funding->workingCapitalBefore->jsonSerialize());
        self::assertSame(2_203_000, $funding->workingCapitalNow->jsonSerialize());
        self::assertSame(523_000, $funding->workingCapitalChange()->jsonSerialize());
        self::assertTrue($funding->agrees(), 'change of the FRNG of the table = change between the two balance sheets');

        // Part II: BFRE before 4 000 + 6 000 - 3 500 - 800 = 5 700, now 13 600 - 5 200 = 8 400 (+2 700);
        // BFRHE 0 then 700 - 1 800 = -1 100; TN 11 100 then 15 430 - 700 = 14 730 (+3 630). 2 700 - 1 100 + 3 630 = 5 230.
        self::assertSame([270_000, -110_000, 363_000], self::amounts($funding->allocation));
        self::assertSame(523_000, Money::sum(array_map(static fn ($line): Money => $line->amount, $funding->allocation))->jsonSerialize());
    }

    public function testTheCashFlowsAddUpToTheChangeOfTheNetCash(): void
    {
        [$now, $before] = self::exercises();
        $funding = FundingTable::compute($now, $before, ManagementAnalysis::compute($now, Retreatments::none())->cafFromResult);

        // Activity 14 380 - 2 700 + 1 100 = 12 780; investment -5 650 + 1 500 = -4 150; financing -1 000 - 4 000 = -5 000.
        self::assertSame([1_278_000, -415_000, -500_000], [$funding->activityFlow()->jsonSerialize(), $funding->investmentFlow()->jsonSerialize(), $funding->financingFlow()->jsonSerialize()]);
        self::assertSame(363_000, $funding->cashChange()->jsonSerialize());
        self::assertTrue($funding->flowsAgree(), 'the flows = the change of the net cash (14 730 - 11 100)');
        self::assertTrue($funding->balanced);
    }

    public function testAResultNotYetAllocatedIsNoDividend(): void
    {
        // The previous result 1 600 still in account 120 and the reserve unchanged at the end of the exercise: nothing was paid.
        [$now, $before] = self::exercises(['120000' => '-1600.00', '106100' => '-400.00', '512100' => '16030.00']);
        $funding = FundingTable::compute($now, $before, ManagementAnalysis::compute($now, Retreatments::none())->cafFromResult);

        self::assertSame(0, $funding->uses[0]->amount->jsonSerialize());
        self::assertTrue($funding->agrees());
        self::assertTrue($funding->flowsAgree());
    }

    public function testTheRatios(): void
    {
        [$now, $before] = self::exercises();
        $ratios = self::byKey(FinancialRatios::compute($now, FunctionalBalanceSheet::compute($now, Retreatments::none()), Money::euros('14380.00'), Retreatments::none(), $before, Money::euros('60000.00'), BigDecimal::of(20), 360));

        // Structure: 52 030 / 30 000 = 1,7343 → 1,73; 20 000 / 32 030 = 0,6244 → 0,62; 20 000 / 14 380 = 1,3908 → 1,39 years.
        // Activity: (75 000 - 60 000) / 60 000 = 25 %; VA 32 000 / 75 000 = 42,666… → 42,67 %; EBE 16 100 / 75 000 = 21,466… → 21,47 %.
        // Profitability: REX 14 100 / (30 000 + BFRE 8 400) = 36,71875 → 36,72 %; RN 12 330 / equity (10 000 + 1 000 + 12 330 + 2 000)
        // = 12 330 / 25 330 = 48,677… → 48,68 %; 12 330 / 75 000 = 16,44 %.
        // Rotation: goods (4 000 + 5 000) / 2 / 39 000 × 360 = 41,538… → 41,54 days; no materials; customers 8 000 / 90 000 × 360 = 32;
        // suppliers 4 000 / (44 000 × 1,2 = 52 800) × 360 = 27,2727… → 27,27.
        self::assertSame(['coverage' => '1.73', 'indebtedness' => '0.62', 'repayment' => '1.39', 'growth' => '25.00', 'value-added' => '42.67', 'gross-margin' => '21.47', 'economic' => '36.72', 'financial' => '48.68', 'commercial' => '16.44', 'goods' => '41.54', 'materials' => null, 'customers' => '32.00', 'suppliers' => '27.27'], $ratios);
    }

    public function testWithoutThePreviousExerciseTheStockIsTheFinalOneAndThereIsNoGrowth(): void
    {
        [$now] = self::exercises();
        $ratios = self::byKey(FinancialRatios::compute($now, FunctionalBalanceSheet::compute($now, Retreatments::none()), Money::euros('14380.00'), Retreatments::none(), null, null, null, 90));

        // A quarter: 5 000 / 39 000 × 90 = 11,538… → 11,54 days; no VAT rate, no credit ratios.
        self::assertSame([null, '11.54', null, null], [$ratios['growth'], $ratios['goods'], $ratios['customers'], $ratios['suppliers']]);
    }

    public function testTheCommercialDaysOfAPeriod(): void
    {
        self::assertSame(360, FinancialRatios::commercialDays(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')));
        self::assertSame(90, FinancialRatios::commercialDays(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31')));
        self::assertSame(100, FinancialRatios::commercialDays(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-04-10')));
        self::assertSame(360, FinancialRatios::commercialDays(new \DateTimeImmutable('2025-07-01'), new \DateTimeImmutable('2026-06-30')));
    }

    /**
     * @param array<int|string, string> $changes accounts of the year-end balance changed
     *
     * @return array{0: StatementFigures, 1: StatementFigures} the exercise, the previous balance sheet
     */
    private static function exercises(array $changes = []): array
    {
        // Before: capital 10 000, reserve 400, result 1 600, subsidy 2 400, provision 300, loan 24 000, suppliers 3 500,
        // VAT due 800 = 43 000; equipment 26 000 - 4 000, goods 4 000 - 100, customers 6 000, bank 11 100 = 43 000.
        $previous = [
            '101300' => '-10000.00', '106100' => '-400.00', '120000' => '-1600.00', '131000' => '-2400.00', '151100' => '-300.00',
            '164000' => '-24000.00', '215400' => '26000.00', '281540' => '-4000.00', '370000' => '4000.00', '397000' => '-100.00',
            '401000' => '-3500.00', '411000' => '6000.00', '445710' => '-800.00', '512100' => '11100.00',
        ];
        $current = array_replace(self::balance(), $changes);
        $report = FinancialStatements::compute(self::layout(), self::accounts($current), self::accounts($previous));
        self::assertTrue($report->isBalanced());

        return [StatementFigures::of($report), StatementFigures::of($report, true)];
    }

    /** @return array<int|string, string> FinancialAnalysisTest's trial balance, 12 330 of profit */
    private static function balance(): array
    {
        return [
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
    }

    /**
     * @param array<int|string, string> $balances
     *
     * @return list<AccountAmount>
     */
    private static function accounts(array $balances): array
    {
        return array_map(static fn (string $number, string $balance): AccountAmount => new AccountAmount($number, 'Compte '.$number, Money::euros($balance)), array_map('strval', array_keys($balances)), array_values($balances));
    }

    private static function layout(): \App\Service\Closing\Statements\StatementLayout
    {
        return StatementLayouts::parse(\dirname(__DIR__, 3).'/fixtures/accounting/financial-statements/pcg-2026.yaml');
    }

    /**
     * @param list<\App\Service\Finance\Analysis\AnalysisLine> $lines
     *
     * @return list<int>
     */
    private static function amounts(array $lines): array
    {
        return array_map(static fn ($line): int => $line->amount->jsonSerialize(), $lines);
    }

    /**
     * @param list<Ratio> $ratios
     *
     * @return array<string, string|null>
     */
    private static function byKey(array $ratios): array
    {
        $values = [];
        foreach ($ratios as $ratio) {
            $values[$ratio->key] = $ratio->value?->__toString();
        }

        return $values;
    }
}
