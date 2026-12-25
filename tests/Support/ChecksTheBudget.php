<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Dossier\Dossier;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\BudgetRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Analytics\Budgets\BudgetReader;
use App\Service\Shared\Money;

/**
 * The budget of 2026 of a case (budgets.yaml), as the screens compute it. In the dossier's context, amounts in cents.
 *
 * The tool pays the external charges and the personnel in their own month: the opening debts to the suppliers and to the
 * social bodies are renewed, not paid on top, so the closing balance sheet still carries them. The investments' depreciation
 * is the tool's: the year's, all told, is that of the register of fixed assets.
 */
trait ChecksTheBudget
{
    /** @param array{sales: int, net: int, payables: int, liabilities: int, depreciation: int, closingCash: int, lowestCash: int} $expected */
    private function assertTheBudget(array $expected, int $stocksEaten = 0): void
    {
        $budgets = static::getContainer()->get(BudgetRepository::class)->findBy([]);
        self::assertCount(1, $budgets);
        ['cash' => $cash, 'statements' => $statements] = static::getContainer()->get(BudgetReader::class)->calculate($budgets[0]);
        self::assertNotNull($cash);
        self::assertNotNull($statements);
        self::assertSame($stocksEaten, Money::sum($statements->lines['stocks'])->cents, 'What the year eats of the opening stocks: nothing when no article of the budget is stocked.');
        self::assertTrue($statements->balanced());
        self::assertSame($expected, [
            'sales' => Money::sum($statements->lines['sales'])->cents,
            'net' => $statements->net->cents,
            'payables' => $statements->liabilities['payables']->cents,
            'liabilities' => $statements->liabilities['liabilities']->cents,
            'depreciation' => Money::sum($cash->depreciation)->cents,
            'closingCash' => $cash->closingCash()->cents,
            'lowestCash' => min(array_map(static fn (Money $month): int => $month->cents, $cash->closingCash)),
        ]);
    }

    /** What the variances' actuals of the budget say was sold in the first quarter, less the books' turnover (accounts 70). */
    private function varianceSalesLessTheBooks(Dossier $dossier): int
    {
        $container = static::getContainer();
        $sold = array_sum(array_column($container->get(BudgetRepository::class)->findBy([])[0]->getVariances()['actuals'], 'revenue'));
        $totals = $container->get(LedgerReader::class)->accountTotals($dossier, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31'), EntryScope::Validated);
        foreach ($container->get(AccountRepository::class)->findPlan($dossier) as $account) {
            if (str_starts_with($account->getNumber(), '70')) {
                $sold += ($totals[(int) $account->getId()] ?? null)?->balance()->cents ?? 0;
            }
        }

        return $sold;
    }
}
