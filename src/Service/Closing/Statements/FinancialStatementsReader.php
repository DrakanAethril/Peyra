<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Entity\Dossier\Dossier;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Ledger\Totals;
use App\Service\Closing\Inventory\InventoryLoans;

/**
 * Reads a dossier's books for its financial statements (step 3.6) and hands them to the pure
 * FinancialStatements: the trial balance of the exercise of the dossier's date from its first day
 * up to that date (or its end once past), the previous exercise's whole when it carries entries (the
 * comparative), and for the annexe what the à-nouveaux opened on and the loans' capital due within a
 * year (the inventory work's tables, step 3.5). Runs in the dossier's context.
 */
final readonly class FinancialStatementsReader
{
    public function __construct(
        private ExerciseRepository $exercises,
        private AccountRepository $accounts,
        private LedgerReader $reader,
        private StatementLayouts $layouts,
        private InventoryLoans $loans,
    ) {
    }

    public function read(Dossier $dossier, EntryScope $scope): StatementsReading
    {
        $exercise = $this->exercises->findAt($dossier, $dossier->getDossierDate());
        if (null === $exercise) {
            return new StatementsReading('Aucun exercice du dossier ne contient sa date : les états se dressent sur l’exercice de la date du dossier.');
        }
        $layout = $this->layouts->for($dossier->getChartCode());
        if (null === $layout) {
            return new StatementsReading('Les états financiers ne sont pas disponibles pour ce plan comptable : Peyra les établit pour les PCG 2025 et 2026.');
        }
        $at = min($dossier->getDossierDate(), $exercise->getEndsOn());
        $start = $exercise->getStartsOn();
        $plan = $this->accounts->findPlan($dossier);

        $current = $this->reader->accountTotals($dossier, $start, $at, $scope);
        $previousExercise = $this->exercises->findAt($dossier, $start->modify('-1 day'));
        $previous = null === $previousExercise ? [] : $this->reader->accountTotals($dossier, $previousExercise->getStartsOn(), $previousExercise->getEndsOn(), $scope);
        $report = FinancialStatements::compute($layout, self::amounts($plan, $current), [] === $previous ? null : self::amounts($plan, $previous));

        $opening = $this->reader->openingTotals($dossier, $start, $at, $scope);
        $movements = [];
        foreach ($plan as $account) {
            $id = (int) $account->getId();
            if (isset($current[$id])) {
                $open = $opening[$id] ?? Totals::zero();
                $movements[] = new AccountMovement($account->getNumber(), $open->balance(), $current[$id]->debit->minus($open->debit), $current[$id]->credit->minus($open->credit));
            }
        }

        return new StatementsReading(
            null,
            $exercise,
            $at,
            [] === $previous ? null : $previousExercise,
            $report,
            FinancialStatements::provisions($layout, $movements),
            FinancialStatements::maturities($report, false),
            FinancialStatements::maturities($report, true, $this->loans->dueWithinYear($dossier, $exercise, $at)),
        );
    }

    /**
     * The balance sheet the exercise opened on (step 5.4b): the lines of the à-nouveaux journal of the
     * exercise of the dossier's date, laid out as statements - what stands for the previous balance
     * sheet when the previous exercise has no entries in the dossier. Null when no exercise or layout.
     */
    public function opening(Dossier $dossier, EntryScope $scope): ?StatementsReport
    {
        $exercise = $this->exercises->findAt($dossier, $dossier->getDossierDate());
        $layout = $this->layouts->for($dossier->getChartCode());
        if (null === $exercise || null === $layout) {
            return null;
        }
        $opening = $this->reader->openingTotals($dossier, $exercise->getStartsOn(), min($dossier->getDossierDate(), $exercise->getEndsOn()), $scope);

        return [] === $opening ? null : FinancialStatements::compute($layout, self::amounts($this->accounts->findPlan($dossier), $opening), null);
    }

    /**
     * @param list<\App\Entity\Accounting\Account> $plan
     * @param array<int, Totals>                   $totals by account id
     *
     * @return list<AccountAmount>
     */
    private static function amounts(array $plan, array $totals): array
    {
        $amounts = [];
        foreach ($plan as $account) {
            $found = $totals[(int) $account->getId()] ?? null;
            if (null !== $found) {
                $amounts[] = new AccountAmount($account->getNumber(), $account->getLabel(), $found->balance());
            }
        }

        return $amounts;
    }
}
