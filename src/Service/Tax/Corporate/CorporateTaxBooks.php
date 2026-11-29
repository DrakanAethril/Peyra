<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Entity\Accounting\Account;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Repository\Accounting\AccountRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Ledger\Totals;
use App\Service\Closing\Statements\AccountAmount;
use App\Service\Closing\Statements\FinancialStatements;
use App\Service\Closing\Statements\StatementLayouts;
use App\Service\Closing\Statements\StatementsReport;
use App\Service\Shared\Money;

/**
 * Reads an exercise's books for its corporate tax (step 3.7a), brouillard included as the financial
 * statements: the income statement's result and net turnover (FinancialStatements over the exercise's
 * trial balance, from its first day up to the dossier's date or its end), and each 2058 line that
 * names accounts - the balance of the accounts, or their movements of the exercise outside the
 * à-nouveaux. Null when the dossier's chart has no statements (the PCG before 2025). Runs in the
 * dossier's context.
 */
final readonly class CorporateTaxBooks
{
    public function __construct(
        private AccountRepository $accounts,
        private LedgerReader $reader,
        private StatementLayouts $layouts,
    ) {
    }

    /**
     * @return array{result: Money, turnover: Money, lines: array<string, TaxBookReading>}|null
     */
    public function read(Dossier $dossier, Exercise $exercise, CorporateTaxForms $forms): ?array
    {
        $layout = $this->layouts->for($dossier->getChartCode());
        if (null === $layout) {
            return null;
        }
        $start = $exercise->getStartsOn();
        $at = min($dossier->getDossierDate(), $exercise->getEndsOn());
        $plan = $this->accounts->findPlan($dossier);
        $totals = $this->reader->accountTotals($dossier, $start, $at, EntryScope::WithDrafts);
        $opening = $this->reader->openingTotals($dossier, $start, $at, EntryScope::WithDrafts);
        $amounts = [];
        foreach ($plan as $account) {
            $found = $totals[(int) $account->getId()] ?? null;
            if (null !== $found) {
                $amounts[] = new AccountAmount($account->getNumber(), $account->getLabel(), $found->balance());
            }
        }
        $report = FinancialStatements::compute($layout, $amounts, null);
        $result = $report->netResult()->amount;

        $lines = [];
        foreach ([...$forms->resultLines(), ...$forms->allocationLines()] as $line) {
            $lines[$line->code] = match ($line->books) {
                null => null,
                'profit' => new TaxBookReading($result->isPositive() ? $result->cents : 0, [], true),
                'loss' => new TaxBookReading($result->isNegative() ? -$result->cents : 0, [], true),
                default => self::accounts($line, $plan, $totals, $opening),
            };
        }

        return ['result' => $result, 'turnover' => $report->turnover->amount, 'lines' => array_filter($lines)];
    }

    /**
     * The exercise's financial statements as the corporate tax reads them (the tax return of step 3.7b
     * is fed from them): its trial balance from its first day up to the dossier's date or its end,
     * brouillard included. Null when the dossier's chart has no statements.
     */
    public function report(Dossier $dossier, Exercise $exercise): ?StatementsReport
    {
        $layout = $this->layouts->for($dossier->getChartCode());
        if (null === $layout) {
            return null;
        }
        $totals = $this->reader->accountTotals($dossier, $exercise->getStartsOn(), min($dossier->getDossierDate(), $exercise->getEndsOn()), EntryScope::WithDrafts);
        $amounts = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $found = $totals[(int) $account->getId()] ?? null;
            if (null !== $found) {
                $amounts[] = new AccountAmount($account->getNumber(), $account->getLabel(), $found->balance());
            }
        }

        return FinancialStatements::compute($layout, $amounts, null);
    }

    /**
     * @param list<Account>      $plan
     * @param array<int, Totals> $totals
     * @param array<int, Totals> $opening
     */
    private static function accounts(TaxFormLine $line, array $plan, array $totals, array $opening): TaxBookReading
    {
        $detail = [];
        $sum = 0;
        foreach ($plan as $account) {
            $number = $account->getNumber();
            $named = array_filter($line->accounts, static fn (string $prefix): bool => str_starts_with($number, $prefix));
            $total = $totals[(int) $account->getId()] ?? null;
            if ([] === $named || null === $total) {
                continue;
            }
            $open = $opening[(int) $account->getId()] ?? Totals::zero();
            $cents = match ($line->books) {
                'debit_balance' => $total->balance()->cents,
                'debit_movements' => $total->debit->minus($open->debit)->cents,
                default => $total->credit->minus($open->credit)->cents,
            };
            if (0 !== $cents) {
                $detail[] = ['account' => $number, 'label' => $account->getLabel(), 'cents' => $cents];
                $sum += $cents;
            }
        }

        return new TaxBookReading($sum, $detail);
    }
}
