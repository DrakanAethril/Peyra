<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\Service\Analytics\AnalyticReconciliation;
use App\Service\Analytics\ReconciliationFigures;
use App\Service\Analytics\ReconciliationRow;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/** The reconciliation with the general accounting (step 5.1), worked out by hand. */
final class AnalyticReconciliationTest extends TestCase
{
    public function testEveryStepOfTheCalculation(): void
    {
        // Charges 100 000 of which 2 000 non incorporable, a use depreciation adding 1 500, the
        // owner's work 3 000 as a charge supplétive, 90 000 of the lines ventilated:
        // E = 100 000 − 2 000 + 1 500 + 3 000 = 102 500 ; F = 90 000 + 1 500 + 3 000 = 94 500 ; G = 8 000.
        // Products 150 000 of which 1 000 non incorporable, 140 000 ventilated: J = 149 000, L = 9 000.
        // M = 140 000 − 94 500 = 45 500 ; N = 45 500 + 1 000 − 2 000 + 3 000 + 1 500 + 9 000 − 8 000 = 50 000 = 150 000 − 100 000.
        $figures = new ReconciliationFigures(
            self::e(100_000), self::e(2_000), self::e(150_000), self::e(1_000),
            self::e(90_000), self::e(140_000), Money::zero(), self::e(3_000), self::e(1_500),
        );
        $table = AnalyticReconciliation::compute($figures);

        self::assertSame(['A' => 100_000, 'B' => 2_000, 'C' => 1_500, 'D' => 3_000, 'E' => 102_500, 'F' => 94_500, 'G' => 8_000], self::amounts($table['charges']));
        self::assertSame(['H' => 150_000, 'I' => 1_000, 'J' => 149_000, 'K' => 140_000, 'L' => 9_000], self::amounts($table['products']));
        self::assertSame(['M' => 45_500, 'N' => 50_000], self::amounts($table['result']));
        self::assertSame(50_000_00, $table['control']->cents);
        self::assertTrue(AnalyticReconciliation::holds($figures));
        self::assertSame('A − B + C + D', $table['charges'][4]->source);
    }

    public function testADifferenceThatTakesChargesAway(): void
    {
        // A book depreciation of 4 000 replaced by a use one of 2 500: C = − 1 500, everything ventilated.
        // E = 50 000 − 1 500 = 48 500 = F ; M = 60 000 − 48 500 = 11 500 ; N = 11 500 − 1 500 = 10 000 = 60 000 − 50 000.
        $figures = new ReconciliationFigures(self::e(50_000), Money::zero(), self::e(60_000), Money::zero(), self::e(50_000), self::e(60_000), Money::zero(), Money::zero(), self::e(-1_500));
        $table = AnalyticReconciliation::compute($figures);

        self::assertSame(0, $table['charges'][6]->amount->cents);
        self::assertSame(['M' => 11_500, 'N' => 10_000], self::amounts($table['result']));
    }

    private static function e(int $euros): Money
    {
        return Money::cents($euros * 100);
    }

    /**
     * @param list<ReconciliationRow> $rows
     *
     * @return array<string, int> euros by letter
     */
    private static function amounts(array $rows): array
    {
        $amounts = [];
        foreach ($rows as $row) {
            $amounts[$row->letter] = intdiv($row->amount->cents, 100);
        }

        return $amounts;
    }
}
