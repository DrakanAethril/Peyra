<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Service\Analytics\Budgets\BudgetRefused;
use App\Service\Analytics\Budgets\CostElement;
use App\Service\Analytics\Budgets\CostVariances;
use App\Service\Analytics\Budgets\SalesVarianceProduct;
use App\Service\Analytics\Budgets\SalesVariances;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The variances on turnover, margin and costs on textbook cases written by hand (lot 5, step 5.3).
 */
final class VariancesTest extends TestCase
{
    /**
     * Budget: A 1 000 at 50 (50 000), B 500 at 80 (40 000) - 90 000 for 1 500 units, an average
     * price of 60. Sold: A 1 100 for 53 900 (49 each), B 450 for 37 800 (84) - 91 700 for 1 550.
     *   Global +1 700. Price: A 53 900 − 55 000 = −1 100, B 37 800 − 36 000 = +1 800: +700.
     *   Volume 55 000 + 36 000 − 90 000 = +1 000: quantity (1 550 − 1 500) × 60 = +3 000,
     *   composition −2 000 (the mix sold leans towards A, the cheaper one).
     * Standard costs A 30, B 45: unit margins 20 and 35, budget margin 20 000 + 17 500 = 37 500,
     * average 25. Actual margin at standard costs (53 900 − 33 000) + (37 800 − 20 250) = 38 450.
     *   Global +950; unit margin 38 450 − (22 000 + 15 750) = +700; volume 37 750 − 37 500 = +250:
     *   quantity 50 × 25 = +1 250, composition −1 000.
     */
    public function testTurnoverAndMargin(): void
    {
        $result = SalesVariances::compute([
            new SalesVarianceProduct('A', 'Produit A', BigDecimal::of('1000'), Money::euros('50'), BigDecimal::of('1100'), Money::euros('53900'), Money::euros('30')),
            new SalesVarianceProduct('B', 'Produit B', BigDecimal::of('500'), Money::euros('80'), BigDecimal::of('450'), Money::euros('37800'), Money::euros('45')),
        ]);

        self::assertSame([-110_000, 180_000], array_map(static fn (SalesVarianceProduct $p): int => $p->priceVariance()->cents, $result->products));
        self::assertSame(['budget' => 9_000_000, 'actual' => 9_170_000, 'average' => 6_000, 'global' => 170_000, 'unit' => 70_000, 'volume' => 100_000, 'quantity' => 300_000, 'composition' => -200_000], self::cents($result->turnover));
        self::assertSame(['budget' => 3_750_000, 'actual' => 3_845_000, 'average' => 2_500, 'global' => 95_000, 'unit' => 70_000, 'volume' => 25_000, 'quantity' => 125_000, 'composition' => -100_000], self::cents($result->margin));
    }

    /**
     * Same quantity, another mix: A 1 100 for 53 900, B 400 for 33 600 - 87 500 for 1 500.
     * Global −2 500 = price (−1 100 + 1 600 = +500) + volume (55 000 + 32 000 − 90 000 = −3 000),
     * all of it composition since the quantity did not move. An average price that is not a whole
     * cent: budget 3 at 10,00 and 4 at 7,51 = 60,04 for 7 → 8,5771… → 8,58; sold 8 of the first for
     * 80,00: quantity (8 − 7) × 8,5771… = 8,58, volume 80,00 − 60,04 = 19,96, composition 11,38.
     */
    public function testCompositionAndRounding(): void
    {
        $mix = SalesVariances::compute([
            new SalesVarianceProduct('A', 'Produit A', BigDecimal::of('1000'), Money::euros('50'), BigDecimal::of('1100'), Money::euros('53900'), Money::zero()),
            new SalesVarianceProduct('B', 'Produit B', BigDecimal::of('500'), Money::euros('80'), BigDecimal::of('400'), Money::euros('33600'), Money::zero()),
        ]);
        self::assertSame([-250_000, 50_000, -300_000, 0, -300_000], [$mix->turnover['global']->cents, $mix->turnover['unit']->cents, $mix->turnover['volume']->cents, $mix->turnover['quantity']->cents, $mix->turnover['composition']->cents]);

        $odd = SalesVariances::compute([
            new SalesVarianceProduct('A', 'A', BigDecimal::of('3'), Money::euros('10'), BigDecimal::of('8'), Money::euros('80'), Money::zero()),
            new SalesVarianceProduct('B', 'B', BigDecimal::of('4'), Money::euros('7.51'), BigDecimal::zero(), Money::zero(), Money::zero()),
        ]);
        self::assertSame([858, 1_996, 858, 1_138], [$odd->turnover['average']?->cents, $odd->turnover['volume']->cents, $odd->turnover['quantity']->cents, $odd->turnover['composition']->cents]);
    }

    /**
     * 1 000 units produced. Material: 2 kg a unit at 5,00; 2 100 kg used for 10 290,00. Standard
     * 2 000 kg, 10 000,00; global +290 = quantity (2 100 − 2 000) × 5 = +500 and price 10 290 −
     * 10 500 = −210. Workshop: 0,5 h a unit at 40,00 an hour, of which 15,00 fixed at a normal 600 h
     * (fixed 9 000); 520 h for 21 500,00. Standard 500 h, 20 000; flexible budget at 520 h: 9 000 +
     * 25 × 520 = 22 000; budget 21 500 − 22 000 = −500, activity 22 000 − 40 × 520 = +1 200 (15 ×
     * the 80 h under normal), yield (520 − 500) × 40 = +800: global +1 500.
     */
    public function testCosts(): void
    {
        $result = CostVariances::compute(BigDecimal::of('1000'), [
            new CostElement('Matière', false, BigDecimal::of('2'), Money::euros('5'), BigDecimal::of('2100'), Money::euros('10290'), Money::zero(), BigDecimal::zero()),
            new CostElement('Atelier', true, BigDecimal::of('0.5'), Money::euros('40'), BigDecimal::of('520'), Money::euros('21500'), Money::euros('9000'), BigDecimal::of('600')),
        ]);

        [$material, $workshop] = $result->rows;
        self::assertSame('2000', (string) $material->standardQuantity);
        self::assertSame([1_000_000, 29_000, 50_000, -21_000], [$material->standardCost->cents, $material->global->cents, $material->quantity->cents, $material->price->cents]);
        self::assertNull($material->activity);
        self::assertSame([2_000_000, 2_200_000, 150_000, -50_000, 120_000, 80_000], [$workshop->standardCost->cents, $workshop->flexibleBudget?->cents, $workshop->global->cents, $workshop->price->cents, $workshop->activity?->cents, $workshop->quantity->cents]);
        self::assertSame(179_000, $result->globalTotal()->cents);
    }

    public function testCentreWithoutNormalActivityIsRefused(): void
    {
        $this->expectException(BudgetRefused::class);
        CostVariances::compute(BigDecimal::of('10'), [new CostElement('Atelier', true, BigDecimal::one(), Money::euros('40'), BigDecimal::of('10'), Money::euros('400'), Money::euros('100'), BigDecimal::zero())]);
    }

    /**
     * @param array<string, ?Money> $parts
     *
     * @return array<string, ?int>
     */
    private static function cents(array $parts): array
    {
        return array_map(static fn (?Money $m): ?int => $m?->cents, $parts);
    }
}
