<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * Reads the dossier's dashboard (step 5.7) at its date, brouillard included as the editions read it:
 * the windows (DashboardWindows), each window's figures through LedgerReader (no balance is stored),
 * the normal VAT rate of the millésime at the dossier's date, then the pure DashboardIndicators and
 * the charts' geometry (TrendChart). A month's cash is the balance at its end, read on the running
 * sum of the months (the first one opens on the à-nouveaux).
 */
final readonly class DashboardReader
{
    public function __construct(
        private ExerciseRepository $exercises,
        private AccountRepository $accounts,
        private LedgerReader $ledger,
        private RegulatoryReader $regulatory,
    ) {
    }

    public function read(Dossier $dossier, DashboardSpan $span): DashboardReading
    {
        $bounds = array_map(static fn (Exercise $exercise): array => [$exercise->getStartsOn(), $exercise->getEndsOn()], $this->exercises->findByDossier($dossier));
        $windows = DashboardWindows::of($dossier->getDossierDate(), $span, $bounds);
        if (null === $windows) {
            return new DashboardReading($span, 'Aucun exercice ne contient la date du dossier : ouvrez-en un dans la fiche société.');
        }
        [$window, $previousWindow] = $windows;
        $snapshot = $this->regulatory->of($dossier)->at($dossier->getDossierDate());
        $vat = $snapshot->has('fiscal.vat.rates') ? $snapshot->decimal('fiscal.vat.rates', 'normal') : null;
        $numbers = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $numbers[(int) $account->getId()] = $account->getNumber();
        }

        $months = [];
        $balances = [];
        foreach (DashboardWindows::months($dossier->getDossierDate(), $bounds) as $month) {
            $movements = $this->pairs($dossier, $month->from, $month->to, $numbers);
            $balances = self::add($balances, $movements);
            $figures = new AccountFigures($movements, self::list($balances));
            $months[] = ['window' => $month, 'sales' => $figures->moved(['70'])->negated(), 'cash' => $figures->balance(['51', '53'])];
        }

        $current = DashboardIndicators::compute($this->figures($dossier, $window, $numbers), $window->days(), $vat);
        // A previous window the books hold nothing in (an exercise opened without its entries) is not compared.
        $previous = null;
        if (null !== $previousWindow) {
            $before = $this->figures($dossier, $previousWindow, $numbers);
            if ([] !== [...$before->movements, ...$before->balances]) {
                $previous = DashboardIndicators::compute($before, $previousWindow->days(), $vat);
            }
        }

        return new DashboardReading(
            $span,
            null,
            $window,
            $previousWindow,
            $current,
            $previous,
            $months,
            [] === $months ? null : TrendChart::bars(
                array_map(static fn (array $month): array => ['label' => FrenchFormat::shortMonth($month['window']->from), 'value' => $month['sales']], $months),
                self::summary('Le chiffre d’affaires HT', $months, 'sales'),
            ),
            [] === $months ? null : TrendChart::line(
                array_map(static fn (array $month): array => ['label' => FrenchFormat::shortMonth($month['window']->from), 'value' => $month['cash']], $months),
                self::summary('La trésorerie en fin de mois', $months, 'cash'),
            ),
        );
    }

    /** @param array<int, string> $numbers account numbers by id */
    private function figures(Dossier $dossier, DashboardWindow $window, array $numbers): AccountFigures
    {
        return new AccountFigures(
            $this->pairs($dossier, $window->from, $window->to, $numbers),
            $this->pairs($dossier, $window->exerciseStart, $window->to, $numbers),
        );
    }

    /**
     * @param array<int, string> $numbers
     *
     * @return list<array{0: string, 1: Money}>
     */
    private function pairs(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to, array $numbers): array
    {
        $pairs = [];
        foreach ($this->ledger->accountTotals($dossier, $from, $to, EntryScope::WithDrafts) as $id => $totals) {
            $pairs[] = [$numbers[$id] ?? '', $totals->balance()];
        }

        return $pairs;
    }

    /**
     * A running sum by account number, kept as « n:number » keys so that no number becomes an integer key.
     *
     * @param array<string, array{0: string, 1: Money}> $running
     * @param list<array{0: string, 1: Money}>          $pairs
     *
     * @return array<string, array{0: string, 1: Money}>
     */
    private static function add(array $running, array $pairs): array
    {
        foreach ($pairs as [$number, $amount]) {
            $key = 'n:'.$number;
            $running[$key] = [$number, ($running[$key][1] ?? Money::zero())->plus($amount)];
        }

        return $running;
    }

    /**
     * @param array<string, array{0: string, 1: Money}> $running
     *
     * @return list<array{0: string, 1: Money}>
     */
    private static function list(array $running): array
    {
        return array_values($running);
    }

    /** @param list<array{window: DashboardWindow, sales: Money, cash: Money}> $months */
    private static function summary(string $what, array $months, string $key): string
    {
        $parts = array_map(static fn (array $month): string => FrenchFormat::period($month['window']->from).' '.FrenchFormat::amountInEuros($month[$key]), $months);

        return $what.' par mois : '.implode(', ', $parts).'.';
    }
}
