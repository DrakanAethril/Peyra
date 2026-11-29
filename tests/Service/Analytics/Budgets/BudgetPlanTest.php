<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Service\Analytics\Budgets\BudgetInput;
use App\Service\Analytics\Budgets\BudgetMaterial;
use App\Service\Analytics\Budgets\BudgetPlan;
use App\Service\Analytics\Budgets\BudgetProduct;
use App\Service\Analytics\Budgets\BudgetRefused;
use App\Service\Analytics\Budgets\BudgetRounding;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use PHPUnit\Framework\TestCase;

/**
 * The budgets of sales, production and supply on cases written by hand (lot 5, step 5.3): every
 * expected figure below was worked out on paper, not copied from the code's output.
 */
final class BudgetPlanTest extends TestCase
{
    /**
     * Three months from January 2027. A sells at 50,00: 100, 120, 150; stock 20, wanted 30, 40, 25.
     * B sells at 80,00: 50, 60, 40; stock 10, wanted 10 each month.
     *   Sales: A 5 000, 6 000, 7 500 (18 500); B 4 000, 4 800, 3 200; by month 9 000, 10 800, 10 700.
     *   Production A: 100 + 30 − 20 = 110; 120 + 40 − 30 = 130; 150 + 25 − 40 = 135. B: 50, 60, 40.
     * Nomenclatures: A takes 2 of M1 and 0,5 of M2; B takes 3 of M1.
     *   M1: 110 × 2 + 50 × 3 = 370; 130 × 2 + 60 × 3 = 440; 135 × 2 + 40 × 3 = 390 (1 200).
     *   M2: 55; 65; 67,5.
     * M1's supply: 4,00 a unit, stock 500, safety 100, 10 days' delay, 60,00 an order, 12 % a year.
     *   D = 1 200 × 12 ÷ 3 = 4 800; Q* = √(2 × 4 800 × 60 ÷ (4 × 0,12)) = √1 200 000 = 1 095,445… → 1 095,45;
     *   N = 4 800 ÷ 1 095,45 = 4,3817… → 4,38; period 360 ÷ 4,38 = 82,191… → 82,19 days;
     *   ordering 4,38 × 60 = 262,80; holding 1 095,45 ÷ 2 × 4 × 0,12 = 262,908 → 262,91; total 525,71.
     * Ordered by 600 (chosen):
     *   January: 500 − 370 = 130, never under 100 - no delivery.
     *   February (28 days): 130 reaches 100 after 30 ÷ 440 of the month = 1,909 days → the 2nd,
     *   ordered on 23 January; 100 + 600 = 700, less the 410 left → 290.
     *   March (31 days): 290 reaches 100 after 190 ÷ 390 × 31 = 15,10 days → the 16th, ordered on the
     *   6th; 700 − 200 = 500. Purchases 0, 2 400,00, 2 400,00.
     */
    public function testTextbookBudgets(): void
    {
        $result = BudgetPlan::compute(self::input('600'));

        [$a, $b] = $result->products;
        self::assertSame([500_000, 600_000, 750_000], self::cents($a->amounts));
        self::assertSame(1_850_000, $a->salesTotal()->cents);
        self::assertSame([400_000, 480_000, 320_000], self::cents($b->amounts));
        self::assertSame([900_000, 1_080_000, 1_070_000], self::cents($result->salesByMonth()));
        self::assertSame(['110', '130', '135'], self::strings($a->production));
        self::assertSame(['20', '30', '40'], self::strings($a->openings));
        self::assertSame(['50', '60', '40'], self::strings($b->production));

        [$m1, $m2] = $result->needs;
        self::assertSame(['M1', 'M2'], [$m1->code, $m2->code]);
        self::assertSame(['370', '440', '390'], self::strings($m1->needs));
        self::assertSame('A 110 × 2 + B 50 × 3', $m1->formulas[0]);
        self::assertSame(['55.0', '65.0', '67.5'], self::strings($m2->needs));

        $supply = $result->supplies[0];
        $wilson = $supply->wilson;
        self::assertNotNull($wilson);
        self::assertSame('4800', (string) $wilson->yearly);
        self::assertSame(['1095.45', '4.38', '82.19'], [(string) $wilson->quantity, (string) $wilson->orders, (string) $wilson->period]);
        self::assertSame([26_280, 26_291, 52_571], [$wilson->orderingCost->cents, $wilson->holdingCost->cents, $wilson->totalCost()->cents]);
        self::assertSame('600', (string) $supply->orderQuantity);
        self::assertSame(['130.00', '290.00', '500.00'], array_map(static fn ($month): string => (string) $month->closing, $supply->months));
        self::assertSame([0, 1, 1], array_map(static fn ($month): int => $month->deliveries, $supply->months));
        self::assertSame([0, 240_000, 240_000], self::cents(array_map(static fn ($month): Money => $month->purchases, $supply->months)));
        self::assertSame(['2027-01-23 → 2027-02-02', '2027-03-06 → 2027-03-16'], array_map(static fn ($delivery): string => $delivery->orderedOn->format('Y-m-d').' → '.$delivery->deliveredOn->format('Y-m-d'), $supply->deliveries));
        self::assertSame(['100.00', '100.00'], array_map(static fn ($delivery): string => (string) $delivery->stockBefore, $supply->deliveries));

        $cells = $result->cells();
        self::assertSame(1_070_000, $cells['sales.total.2']->cents);
        self::assertSame(13_500, $cells['production.A.2']->cents);
        self::assertSame(6_750, $cells['need.M2.2']->cents);
        self::assertSame(109_545, $cells['wilson.M1.q']->cents);
        self::assertSame(52_571, $cells['wilson.M1.cost']->cents);
        self::assertSame(29_000, $cells['supply.M1.closing.1']->cents);
    }

    /**
     * Ordered by the Wilson quantity, 1 095,45: February's delivery leaves 100 + 1 095,45 − 410 =
     * 785,45; March ends at 785,45 − 390 = 395,45, no delivery. Purchases 1 095,45 × 4 = 4 381,80.
     */
    public function testOrderedAtTheEconomicQuantity(): void
    {
        $supply = BudgetPlan::compute(self::input(null))->supplies[0];

        self::assertSame('1095.45', (string) $supply->orderQuantity);
        self::assertSame(['130.00', '785.45', '395.45'], array_map(static fn ($month): string => (string) $month->closing, $supply->months));
        self::assertSame(438_180, $supply->purchasesTotal()->cents);
    }

    /**
     * The perfect textbook Wilson case: D = 3 600 a year, 200,00 an order, 40,00 a unit, 10 %.
     *   Q* = √(2 × 3 600 × 200 ÷ 4) = √360 000 = 600; N = 6; period 60 days; 1 200 + 1 200 = 2 400.
     */
    public function testWilsonPerfectSquare(): void
    {
        $input = new BudgetInput(new \DateTimeImmutable('2026-01-01'), 12, [
            new BudgetProduct('P', 'P', 'u', Money::cents(10_000), BigDecimal::zero(), array_fill(0, 12, BigDecimal::of(300)), array_fill(0, 12, BigDecimal::zero()), [['code' => 'M', 'quantity' => BigDecimal::one()]]),
        ], [
            new BudgetMaterial('M', 'M', 'u', Money::cents(4_000), BigDecimal::of(10_000), BigDecimal::zero(), 0, Money::cents(20_000), BigDecimal::of(10), null),
        ], []);
        $wilson = BudgetPlan::compute($input)->supplies[0]->wilson;

        self::assertNotNull($wilson);
        self::assertSame(['600.00', '6.00', '60.00'], [(string) $wilson->quantity, (string) $wilson->orders, (string) $wilson->period]);
        self::assertSame([120_000, 120_000, 240_000], [$wilson->orderingCost->cents, $wilson->holdingCost->cents, $wilson->totalCost()->cents]);
    }

    /** √1 800 000 = 1 341,6407… → 1 341,64; √1,010025 = 1,005 exactly → 1,01 (half up); √0 = 0. */
    public function testSquareRootToTheHundredth(): void
    {
        self::assertSame('1341.64', (string) BudgetRounding::squareRootHundredths(BigRational::of(1_800_000)));
        self::assertSame('1.01', (string) BudgetRounding::squareRootHundredths(BigRational::of('1.010025')));
        self::assertSame('0.33', (string) BudgetRounding::squareRootHundredths(BigRational::ofFraction(1, 9)));
        self::assertSame('0.00', (string) BudgetRounding::squareRootHundredths(BigRational::zero()));
    }

    public function testRefusals(): void
    {
        $input = self::input('600');
        $product = $input->products[0];
        $finals = $product->finalStocks;
        $finals[1] = BigDecimal::zero();
        $finals[0] = BigDecimal::of(200);
        try {
            BudgetPlan::compute(new BudgetInput($input->firstMonth, 3, [new BudgetProduct('A', 'A', 'u', $product->price, $product->initialStock, $product->sales, $finals, $product->materials)], [], []));
            self::fail('A negative production is refused.');
        } catch (BudgetRefused $refused) {
            self::assertStringContainsString('A, février 2027', $refused->getMessage());
        }

        $free = new BudgetMaterial('M1', 'M1', 'u', Money::zero(), BigDecimal::of(500), BigDecimal::of(100), 10, Money::zero(), BigDecimal::zero(), null);
        $supply = BudgetPlan::compute(new BudgetInput($input->firstMonth, 3, $input->products, [$free], []))->supplies[0];
        self::assertNull($supply->wilson);
        self::assertSame([], $supply->months);
        self::assertStringContainsString('saisissez la quantité commandée', (string) $supply->refusal);
    }

    private static function input(?string $quantity): BudgetInput
    {
        $n = static fn (string ...$values): array => array_map(static fn (string $value): BigDecimal => BigDecimal::of($value), $values);

        return new BudgetInput(new \DateTimeImmutable('2027-01-01'), 3, [
            new BudgetProduct('A', 'Produit A', 'u', Money::cents(5_000), BigDecimal::of(20), $n('100', '120', '150'), $n('30', '40', '25'), [['code' => 'M1', 'quantity' => BigDecimal::of(2)], ['code' => 'M2', 'quantity' => BigDecimal::of('0.5')]]),
            new BudgetProduct('B', 'Produit B', 'u', Money::cents(8_000), BigDecimal::of(10), $n('50', '60', '40'), $n('10', '10', '10'), [['code' => 'M1', 'quantity' => BigDecimal::of(3)]]),
        ], [
            new BudgetMaterial('M1', 'Matière 1', 'u', Money::cents(400), BigDecimal::of(500), BigDecimal::of(100), 10, Money::cents(6_000), BigDecimal::of(12), null === $quantity ? null : BigDecimal::of($quantity)),
        ], ['M1' => 'Matière 1', 'M2' => 'Matière 2']);
    }

    /**
     * @param list<Money> $amounts
     *
     * @return list<int>
     */
    private static function cents(array $amounts): array
    {
        return array_map(static fn (Money $amount): int => $amount->cents, $amounts);
    }

    /**
     * @param list<BigDecimal> $numbers
     *
     * @return list<string>
     */
    private static function strings(array $numbers): array
    {
        return array_map('strval', $numbers);
    }
}
