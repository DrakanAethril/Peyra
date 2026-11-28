<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Service\Analytics\Budgets\BudgetAccounts;
use App\Service\Analytics\Budgets\TrackingRow;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/** Where the actual is read, and the follow-up's gaps (lot 5, step 5.3b), on figures written by hand. */
final class BudgetTrackingTest extends TestCase
{
    /**
     * A month's balances: 701000 credit 12 000 and 709000 debit 300 (sales 11 700), 601000 4 000 and
     * 609100 credit 150 (purchases 3 850), 603100 debit 200 and 713500 credit 500 (stocks −300), 613200
     * 1 200, 641000 5 000, 681120 800, 661160 70; 445660 and 512100 go to no line.
     */
    public function testLinesReadByAccountNumber(): void
    {
        $lines = BudgetAccounts::lines([
            '#701000' => Money::euros('-12000'), '#709000' => Money::euros('300'),
            '#601000' => Money::euros('4000'), '#609100' => Money::euros('-150'),
            '#603100' => Money::euros('200'), '#713500' => Money::euros('-500'),
            '#613200' => Money::euros('1200'), '#641000' => Money::euros('5000'),
            '#681120' => Money::euros('800'), '#661160' => Money::euros('70'),
            '#445660' => Money::euros('900'), '#512100' => Money::euros('3000'),
        ]);

        self::assertSame(['sales' => 1_170_000, 'purchases' => 385_000, 'stocks' => -30_000, 'external' => 120_000, 'personnel' => 500_000, 'depreciation' => 80_000, 'interest' => 7_000], array_map(static fn (Money $m): int => $m->cents, $lines));
        self::assertTrue(BudgetAccounts::isCash('512100'));
        self::assertTrue(BudgetAccounts::isCash('531000'));
        self::assertFalse(BudgetAccounts::isCash('519000'));
    }

    /**
     * Budget 100, 120, 130; actual 90 and 125, the third month not begun: gaps −10, +5; to date
     * budget 220, actual 215, gap −5. The cash is a balance: to date, the last month read.
     */
    public function testGapsAndCumuls(): void
    {
        $euros = static fn (string ...$values): array => array_values(array_map(static fn (string $e): Money => Money::euros($e), $values));
        $row = new TrackingRow('Ventes', $euros('100', '120', '130'), [...$euros('90', '125'), null]);
        self::assertSame([-1_000, 500, null], [$row->gap(0)?->cents, $row->gap(1)?->cents, $row->gap(2)?->cents]);
        self::assertSame([22_000, 21_500, -500], [$row->budgetToDate()->cents, $row->actualToDate()->cents, $row->gapToDate()->cents]);

        $cash = new TrackingRow('Trésorerie', $euros('100', '120', '130'), [...$euros('90', '125'), null], true);
        self::assertSame([12_000, 12_500, 500], [$cash->budgetToDate()->cents, $cash->actualToDate()->cents, $cash->gapToDate()->cents]);
    }
}
