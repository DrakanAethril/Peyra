<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Entity\Analytics\AnalyticSection;
use App\Entity\Analytics\Budget;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Analytics\AnalyticBalanceLine;
use App\Service\Analytics\AnalyticReader;
use App\Service\Shared\Money;

/**
 * The follow-up of the actual against the budget (lot 5, step 5.3), month by month: each line of the
 * forecast income statement against the balance of its accounts in the month (BudgetAccounts), the
 * cash at the month's end against the bank and cash accounts, and each product's sales against
 * the products of its analytic section on 70. Validated entries only; a month that has not begun
 * at the dossier's date has no actual.
 */
final readonly class BudgetActuals
{
    public function __construct(
        private LedgerReader $ledger,
        private AccountRepository $accounts,
        private AnalyticReader $analytics,
        private AnalyticSectionRepository $sections,
    ) {
    }

    /** @return array{lines: list<TrackingRow>, products: list<TrackingRow>} */
    public function read(Budget $budget, StatementsResult $statements, CashResult $cash, BudgetResult $plan, \DateTimeImmutable $today): array
    {
        $dossier = $budget->getDossier();
        $numbers = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $numbers[(int) $account->getId()] = $account->getNumber();
        }
        $actualLines = array_fill_keys(array_keys(ForecastStatements::INCOME), []);
        $actualCash = [];
        foreach ($statements->months as $m => $start) {
            $end = $start->modify('last day of this month');
            if ($start > $today) {
                foreach (array_keys($actualLines) as $line) {
                    $actualLines[$line][] = null;
                }
                $actualCash[] = null;
                continue;
            }
            $balances = [];
            foreach ($this->ledger->accountTotals($dossier, $start, $end, EntryScope::Validated) as $id => $totals) {
                $balances['#'.($numbers[$id] ?? '')] = $totals->balance();
            }
            foreach (BudgetAccounts::lines($balances) as $line => $amount) {
                $actualLines[$line][] = $amount;
            }
            $cashBalance = Money::zero();
            foreach ($this->ledger->accountTotals($dossier, $this->ledger->exerciseStart($dossier, $end), $end, EntryScope::Validated) as $id => $totals) {
                if (BudgetAccounts::isCash($numbers[$id] ?? '')) {
                    $cashBalance = $cashBalance->plus($totals->balance());
                }
            }
            $actualCash[] = $cashBalance;
        }
        $lines = [];
        foreach (ForecastStatements::INCOME as $line => $label) {
            $lines[] = new TrackingRow($label, $statements->lines[$line], $actualLines[$line]);
        }
        $lines[] = new TrackingRow('Trésorerie en fin de mois', $cash->closingCash, $actualCash, true);

        $products = [];
        foreach ($budget->getTracking() as $row) {
            $section = $this->sections->findOneBy(['code' => $row['section']]);
            $productPlan = null;
            foreach ($plan->products as $candidate) {
                if ($candidate->product->code === $row['article']) {
                    $productPlan = $candidate;
                }
            }
            if (null === $section || null === $productPlan) {
                continue;
            }
            $actual = [];
            foreach ($statements->months as $start) {
                $actual[] = $start > $today ? null : $this->sectionSales($section, $start, $start->modify('last day of this month'));
            }
            $products[] = new TrackingRow($row['article'].' · '.$productPlan->product->label.' (section '.$section->getCode().')', $productPlan->amounts, $actual);
        }

        return ['lines' => $lines, 'products' => $products];
    }

    /** What the section's products on 70 add up to in the window. */
    private function sectionSales(AnalyticSection $section, \DateTimeImmutable $from, \DateTimeImmutable $to): Money
    {
        foreach ($this->analytics->balance($section->getAxis(), $from, $to, EntryScope::Validated) as $balance) {
            if ($balance->section->getId() === $section->getId()) {
                return Money::sum(array_map(static fn (AnalyticBalanceLine $line): Money => null !== $line->account && str_starts_with($line->account, '70') ? $line->products : Money::zero(), $balance->lines));
            }
        }

        return Money::zero();
    }
}
