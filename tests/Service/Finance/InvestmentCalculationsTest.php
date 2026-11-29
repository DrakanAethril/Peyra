<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance;

use App\Service\Finance\Investment\FinancingComparison;
use App\Service\Finance\Investment\FundingPlan;
use App\Service\Finance\Investment\InvestmentProject;
use App\Service\Finance\Investment\LeaseInput;
use App\Service\Finance\Investment\LoanMode;
use App\Service\Finance\Investment\LoanRow;
use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Finance\Investment\ProjectInput;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * Investment and financing as pure functions (step 5.5), on a textbook case written by hand: a
 * machine of 100 000 € over five years, EBE 40 000 € a year, IS 25 %, discount rate 10 %; a loan
 * of 100 000 € at 5 % over five years; a lease of five rents of 25 000 € and an option of 1 000 €.
 * Every expected figure is worked out apart, in the comments.
 */
final class InvestmentCalculationsTest extends TestCase
{
    public function testNetCashFlowsNpvIndexAndPayback(): void
    {
        $project = new InvestmentProject(self::project());
        // Depreciation 20 000 a year; IS = 25 % × (40 000 − 20 000) = 5 000; FNT = 40 000 − 5 000 = 35 000.
        self::assertSame(-10_000_000, $project->years[0]->flow->cents);
        foreach (\array_slice($project->years, 1) as $year) {
            self::assertSame(2_000_000, $year->depreciation->cents);
            self::assertSame(500_000, $year->tax->cents);
            self::assertSame(3_500_000, $year->caf()->cents);
            self::assertSame(3_500_000, $year->flow->cents);
        }
        // 35 000 / 1,1ᵏ: 31 818,18 · 28 925,62 · 26 296,02 · 23 905,47 · 21 732,25 (each to the cent).
        self::assertSame([3_181_818, 2_892_562, 2_629_602, 2_390_547, 2_173_225], array_map(static fn ($year): int => $year->discounted->cents, \array_slice($project->years, 1)));
        // VAN = 132 677,54 − 100 000 = 32 677,54; IP = 132 677,54 / 100 000 = 1,33.
        self::assertSame(3_267_754, $project->npv->cents);
        self::assertSame('1.33', (string) $project->index);
        // Cumulated: −68 181,82 · −39 256,20 · −12 960,18 · +10 945,29: the 4th year,
        // 12 960,18 / 23 905,47 × 360 = 195,17 days → 3 years, 6 months and 15 days.
        self::assertSame(['years' => 3, 'months' => 6, 'days' => 15], $project->payback);
    }

    public function testIrrCancelsTheNpv(): void
    {
        $project = new InvestmentProject(self::project());
        // 100 000 = 35 000 × (1 − (1 + r)⁻⁵) / r: r = 22,1063 % (worked apart to 40 digits).
        self::assertSame('22.11', (string) $project->irrPercent());
        self::assertNotNull($project->irr);
        self::assertTrue(InvestmentProject::npvAt($project->flows(), $project->irr)->abs()->isLessThan(1), 'The NPV at the IRR is within a cent of 0.');
        self::assertTrue(InvestmentProject::npvAt($project->flows(), BigDecimal::of('0.2210'))->isPositive());
        self::assertTrue(InvestmentProject::npvAt($project->flows(), BigDecimal::of('0.2212'))->isNegative());
        // No change of sign: no IRR.
        self::assertNull(InvestmentProject::irr([Money::cents(100), Money::cents(100)]));
    }

    public function testResaleValueAndWorkingCapital(): void
    {
        // 30 000 over 3 years, resale 3 000 (IS 25 % → 2 250 net), BFR 5 000 recovered at the end,
        // EBE 15 000; depreciation 10 000; IS 1 250; CAF 13 750; last flow 13 750 + 2 250 + 5 000.
        $input = new ProjectInput(Money::cents(3_000_000), 3, Money::cents(300_000), Money::cents(500_000), BigDecimal::of(8), BigDecimal::of(25), array_fill(0, 3, Money::cents(2_500_000)), array_fill(0, 3, Money::cents(1_000_000)));
        $project = new InvestmentProject($input);
        self::assertSame([-3_500_000, 1_375_000, 1_375_000, 2_100_000], array_map(static fn (Money $flow): int => $flow->cents, $project->flows()));
        self::assertSame(225_000, $project->years[3]->residual->cents);
        // 13 750/1,08 = 12 731,48; /1,1664 = 11 788,41; 21 000/1,259712 = 16 670,48; VAN = 41 190,37 − 35 000.
        self::assertSame(619_037, $project->npv->cents);
    }

    public function testConstantAnnuities(): void
    {
        $loan = new LoanSchedule(LoanMode::Annuity, Money::cents(10_000_000), BigDecimal::of(5), 5);
        // a = 100 000 × 0,05 / (1 − 1,05⁻⁵) = 23 097,48; interests to the cent; the last row repays 21 997,61.
        self::assertSame([
            [500_000, 1_809_748, 2_309_748, 8_190_252],
            [409_513, 1_900_235, 2_309_748, 6_290_017],
            [314_501, 1_995_247, 2_309_748, 4_294_770],
            [214_739, 2_095_009, 2_309_748, 2_199_761],
            [109_988, 2_199_761, 2_309_749, 0],
        ], array_map(static fn (LoanRow $row): array => [$row->interest->cents, $row->amortization->cents, $row->payment->cents, $row->closing->cents], $loan->rows));
        self::assertSame(10_000_000, $loan->totalAmortization()->cents);
    }

    public function testConstantAmortization(): void
    {
        $loan = new LoanSchedule(LoanMode::Constant, Money::cents(10_000_000), BigDecimal::of(5), 5);
        // 20 000 a year; interests 5 000, 4 000, 3 000, 2 000, 1 000.
        self::assertSame([2_500_000, 2_400_000, 2_300_000, 2_200_000, 2_100_000], array_map(static fn (LoanRow $row): int => $row->payment->cents, $loan->rows));
        self::assertSame(1_500_000, $loan->totalInterest()->cents);
    }

    public function testAmortizationsAddUpToTheCapital(): void
    {
        foreach ([[1_234_567, '3.7', 7], [25_000_000, '0.375', 240], [99_999, '0', 3], [10_000, '12', 11]] as [$capital, $rate, $periods]) {
            foreach (LoanMode::cases() as $mode) {
                $loan = new LoanSchedule($mode, Money::cents($capital), BigDecimal::of($rate), $periods);
                self::assertSame($capital, $loan->totalAmortization()->cents);
                self::assertSame(0, $loan->rows[$periods - 1]->closing->cents);
                self::assertSame($loan->totalPayments()->cents, $capital + $loan->totalInterest()->cents);
            }
        }
    }

    public function testFinancingComparison(): void
    {
        $loan = new LoanSchedule(LoanMode::Annuity, Money::cents(10_000_000), BigDecimal::of(5), 5);
        $comparison = new FinancingComparison(self::project(), $loan, new LeaseInput(Money::cents(2_500_000), 5, Money::cents(100_000)));
        [$self, $borrow, $lease] = $comparison->modes;
        // Self-financing: 100 000 − 5 000 × (0,909… + … + 0,620…) = 100 000 − 18 953,93.
        self::assertSame(8_104_607, $self->cost()->cents);
        // Loan: (annuity − 25 % × (interest + 20 000)) / 1,1ᵏ: 15 315,89 + 14 110,50 + 13 006,18 + 11 994,15 + 11 066,38.
        self::assertSame(6_549_310, $borrow->cost()->cents);
        // Lease: 25 000 at 0; 18 750 / 1,1ᵏ for k = 1 to 4; option 1 000 − saving 6 250 at 5.
        self::assertSame(8_117_513, $lease->cost()->cents);
        self::assertSame('loan', $comparison->best()->key);
    }

    public function testFundingPlan(): void
    {
        $loan = new LoanSchedule(LoanMode::Annuity, Money::cents(10_000_000), BigDecimal::of(5), 5);
        $plan = new FundingPlan(self::project(), $loan, Money::zero(), Money::cents(1_000_000));
        self::assertSame(0, $plan->years[0]->gap()->cents);
        // Year 1: IS = 25 % × (40 000 − 20 000 − 5 000) = 3 750; CAF = 40 000 − 5 000 − 3 750 = 31 250;
        // gap = 31 250 − 18 097,48 = 13 152,52; cash = 10 000 + 13 152,52.
        self::assertSame(3_125_000, $plan->years[1]->caf->cents);
        self::assertSame(1_315_252, $plan->years[1]->gap()->cents);
        self::assertSame(2_315_252, $plan->years[1]->closingCash->cents);
        $gaps = array_sum(array_map(static fn ($year): int => $year->gap()->cents, $plan->years));
        self::assertSame(1_000_000 + $gaps, $plan->years[5]->closingCash->cents);
        self::assertSame(1_000_000, $plan->lowestCash()->cents);
    }

    private static function project(): ProjectInput
    {
        return new ProjectInput(Money::cents(10_000_000), 5, Money::zero(), Money::zero(), BigDecimal::of(10), BigDecimal::of(25), array_fill(0, 5, Money::cents(6_000_000)), array_fill(0, 5, Money::cents(2_000_000)));
    }
}
