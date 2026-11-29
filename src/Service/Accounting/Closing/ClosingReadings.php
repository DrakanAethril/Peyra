<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Closing\InventoryWorkState;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryLineRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Repository\Dossier\RestorePointRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Dossier\Exercises;
use App\Service\Dossier\Restore\RestorePointRules;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Vat\VatPeriod;
use App\Service\Tax\Vat\VatPeriods;
use App\Service\Tax\Vat\VatReconciliation;
use App\Service\Tax\Vat\VatReturns;

/**
 * What the closing of a period or of an exercise reads in the dossier (step 3.8): the facts its controls
 * judge (ClosingFacts, ClosingChecks), the exercise to close, the next one, and the à-nouveaux the closing
 * would generate (OpeningEntries). Inside the dossier's context; writes nothing.
 */
final readonly class ClosingReadings
{
    /** The suspense accounts (« comptes d'attente ») that must be settled when an exercise closes. */
    private const array SUSPENSE = ['471', '472', '473', '474', '475'];

    public function __construct(
        private ExerciseRepository $exercises,
        private PeriodRepository $periods,
        private EntryRepository $entries,
        private EntryLineRepository $lines,
        private AccountRepository $accounts,
        private JournalRepository $journals,
        private BankStatementRepository $statements,
        private MonthlyPayslipRepository $payslips,
        private PayrollMonthClosureRepository $payrollClosures,
        private RestorePointRepository $points,
        private LedgerReader $ledger,
        private VatReturns $vat,
        private InventoryWorks $inventory,
    ) {
    }

    /** The exercise a closing is for: the oldest still open. */
    public function exerciseToClose(Dossier $dossier): ?Exercise
    {
        $open = array_filter($this->exercises->findByDossier($dossier), static fn (Exercise $exercise): bool => !$exercise->isClosed());

        return [] === $open ? null : end($open);
    }

    /** The exercise that starts the day after this one ends, if it is open yet. */
    public function next(Dossier $dossier, Exercise $exercise): ?Exercise
    {
        return $this->exercises->findAt($dossier, $exercise->getEndsOn()->modify('+1 day'));
    }

    /** @return array{code: string, start: \DateTimeImmutable, end: \DateTimeImmutable} the bounds of the next exercise when it has to be opened: twelve months */
    public static function nextBounds(Exercise $exercise): array
    {
        return Exercises::followingBounds($exercise);
    }

    public static function openingDocument(string $code): string
    {
        return 'AN-'.$code;
    }

    public static function pointName(Exercise $exercise): string
    {
        return 'Avant clôture de l’exercice '.$exercise->getCode();
    }

    public function periodFacts(Dossier $dossier, Period $period): ClosingFacts
    {
        $exercise = $period->getExercise();
        $refusals = [];
        if ($exercise->isClosed()) {
            $refusals[] = \sprintf('L’exercice %s est clos : ses périodes le sont aussi.', $exercise->getCode());
        } elseif ($period->isClosed()) {
            $refusals[] = \sprintf('La période %s est déjà close.', mb_strtolower($period->getLabel()));
        } else {
            // The à-nouveaux of the exercise before are dated this one's first day: its periods wait for its closing (review 3.9).
            $earlierExercise = $this->exerciseToClose($dossier);
            if (null !== $earlierExercise && $earlierExercise->getStartsOn() < $exercise->getStartsOn()) {
                $refusals[] = \sprintf('L’exercice %s n’est pas clos : ses à-nouveaux entreront dans celui-ci, dont les périodes se closent après lui.', $earlierExercise->getCode());
            }
            foreach ($this->periods->findByExercise($exercise) as $earlier) {
                if ($earlier->getStartsOn() < $period->getStartsOn() && !$earlier->isClosed()) {
                    $refusals[] = \sprintf('Les périodes se closent dans l’ordre : closez d’abord %s.', mb_strtolower($earlier->getLabel()));
                    break;
                }
            }
            if ($dossier->getDossierDate() < $period->getEndsOn()) {
                $refusals[] = \sprintf('La période se termine le %s : la date du dossier (%s) ne l’a pas atteint.', FrenchFormat::date($period->getEndsOn()), FrenchFormat::date($dossier->getDossierDate()));
            }
        }

        $vat = null;
        $months = $this->vat->settingsOf($dossier)->getRegime()->months();
        if (null !== $months) {
            $vatPeriod = VatPeriods::of($period->getStartsOn(), $months);
            if ($vatPeriod->end->format('Y-m-d') === $period->getEndsOn()->format('Y-m-d')) {
                $vat = $this->vatFaults($dossier, [$vatPeriod]);
            }
        }

        return new ClosingFacts(
            exercise: false,
            drafts: \count($this->entries->findDrafts(null, $period)),
            vat: $vat,
            bank: $this->bankFaults($dossier, $period->getStartsOn(), $period->getEndsOn()),
            payroll: $this->payrollFaults($dossier, $period->getStartsOn()),
            refusals: $refusals,
        );
    }

    public function exerciseFacts(Dossier $dossier, Exercise $exercise): ClosingFacts
    {
        $refusals = [];
        if ($exercise->isClosed()) {
            $refusals[] = \sprintf('L’exercice %s est déjà clos.', $exercise->getCode());

            return new ClosingFacts(exercise: true, drafts: 0, refusals: $refusals);
        }
        $start = $exercise->getStartsOn();
        $end = $exercise->getEndsOn();
        $earlier = $this->exerciseToClose($dossier);
        if (null !== $earlier && $earlier->getId() !== $exercise->getId()) {
            $refusals[] = \sprintf('Les exercices se closent dans l’ordre : closez d’abord l’exercice %s.', $earlier->getCode());
        }
        if ($dossier->getDossierDate() < $end) {
            $refusals[] = \sprintf('L’exercice se termine le %s : la date du dossier (%s) ne l’a pas atteint.', FrenchFormat::date($end), FrenchFormat::date($dossier->getDossierDate()));
        }
        if ([] === $this->journals->findByType($dossier, JournalType::Opening)) {
            $refusals[] = 'Le dossier n’a pas de journal d’à-nouveaux : créez-en un (Comptabilité › Paramètres comptables › Journaux).';
        }
        $next = $this->next($dossier, $exercise);
        if (null !== $next) {
            $standing = $this->standingOpening($dossier, $next);
            if ([] !== $standing) {
                $refusals[] = \sprintf('L’exercice %s porte déjà des à-nouveaux (%s) : la clôture les génère. Supprimez-les ou contrepassez-les d’abord.', $next->getCode(), implode(', ', array_unique(array_map(static fn (Entry $entry): string => $entry->getDocument(), $standing))));
            }
        }
        $opening = $this->opening($exercise, true);
        if (!$opening->isBalanced()) {
            $refusals[] = \sprintf('Les comptes des classes 8 et 9 gardent un solde de %s : les à-nouveaux ne s’équilibreraient pas.', FrenchFormat::amount($opening->leftOut->abs()));
        }
        $resultAccount = $opening->result->isPositive() ? OpeningEntries::PROFIT_ACCOUNT : ($opening->result->isNegative() ? OpeningEntries::LOSS_ACCOUNT : null);
        if (null !== $resultAccount && null === $this->accounts->findOneByNumber($dossier, $resultAccount)) {
            $refusals[] = \sprintf('Le compte %s, qui reçoit le résultat, n’est pas dans le plan du dossier : ajoutez-le.', $resultAccount);
        }
        if (RestorePointRules::limitReached($this->points->countAgainstLimit($dossier))) {
            $refusals[] = 'La clôture pose d’abord un point de restauration, et '.mb_lcfirst(RestorePointRules::LIMIT_REACHED);
        }

        $suspense = [];
        $debit = Money::zero();
        $credit = Money::zero();
        $plan = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $plan[(int) $account->getId()] = $account->getNumber();
        }
        foreach ($this->ledger->accountTotals($dossier, $start, $end, EntryScope::WithDrafts) as $id => $totals) {
            $debit = $debit->plus($totals->debit);
            $credit = $credit->plus($totals->credit);
            $number = $plan[$id] ?? '';
            if (\in_array(substr($number, 0, 3), self::SUSPENSE, true) && !$totals->balance()->isZero()) {
                $suspense[$number] = $totals->balance();
            }
        }
        ksort($suspense, \SORT_STRING);

        $vat = null;
        $months = $this->vat->settingsOf($dossier)->getRegime()->months();
        if (null !== $months) {
            $vat = $this->vatFaults($dossier, VatPeriods::over($start, $end, $months));
        }

        $inventory = [];
        foreach ($this->inventory->board($dossier, $exercise, true) as $row) {
            if (InventoryWorkState::ToPost === $row->state || InventoryWorkState::ToDo === $row->state) {
                $inventory[] = mb_lcfirst($row->label);
            }
        }

        return new ClosingFacts(
            exercise: true,
            drafts: $this->entries->countDraftsInExercise($exercise),
            suspense: $suspense,
            toLetter: LetteringAtClosing::keysToLetter(array_values(array_filter($this->closingLines($exercise, false), static fn (ClosingLine $line): bool => $line->lettrable))),
            vat: $vat,
            bank: $this->bankFaults($dossier, $start, $end),
            inventory: $inventory,
            corporateTax: [] !== $this->standing($dossier, CorporateTaxReturns::taxDocument($exercise)),
            debit: $debit,
            credit: $credit,
            refusals: $refusals,
        );
    }

    /** The à-nouveaux the closing would generate - from the validated lines, plus the brouillard it would validate when asked. */
    public function opening(Exercise $exercise, bool $withDrafts): OpeningComputation
    {
        $crossing = LetteringAtClosing::crossingKeys(array_map(static fn (array $line): array => [
            'account' => $line['account'], 'thirdParty' => $line['thirdParty'], 'letter' => $line['letter'], 'closing' => $line['exercise'] === $exercise->getId(),
        ], $this->lines->findLetteredInOpenExercises()));

        return OpeningEntries::compute($this->closingLines($exercise, $withDrafts), $exercise->getCode(), 'Solde au '.FrenchFormat::date($exercise->getEndsOn()), $crossing);
    }

    /** @return list<ClosingLine> */
    public function closingLines(Exercise $exercise, bool $withDrafts): array
    {
        $lines = [];
        foreach ($this->entries->findForClosing($exercise, $withDrafts) as $entry) {
            foreach ($entry->getLines() as $line) {
                $account = $line->getAccount();
                $lines[] = new ClosingLine(
                    $account->getNumber(),
                    $account->isLettrable(),
                    $line->getThirdParty()?->getCode() ?? '',
                    $line->getLetter(),
                    $line->getDebit(),
                    $line->getCredit(),
                    $line->getDueDate(),
                    $entry->getDocument(),
                    '' === $line->getLabel() ? $entry->getLabel() : $line->getLabel(),
                );
            }
        }

        return $lines;
    }

    /** @return list<Entry> the entries of the next exercise's à-nouveaux journal still standing - neither a reversal nor reversed */
    public function standingOpening(Dossier $dossier, Exercise $next): array
    {
        $standing = [];
        foreach ($this->journals->findByType($dossier, JournalType::Opening) as $journal) {
            foreach ($this->entries->findInJournalExercise($journal, $next) as $entry) {
                if (EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry)) {
                    $standing[] = $entry;
                }
            }
        }

        return $standing;
    }

    /** @return list<Entry> the entries of a pièce still standing */
    private function standing(Dossier $dossier, string $document): array
    {
        return array_values(array_filter(
            $this->entries->findByDocumentReference($dossier, $document),
            fn (Entry $entry): bool => EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry),
        ));
    }

    /**
     * @param list<VatPeriod> $periods
     *
     * @return list<string>
     */
    private function vatFaults(Dossier $dossier, array $periods): array
    {
        $faults = [];
        foreach ($periods as $period) {
            $bench = $this->vat->workbench($dossier, $period);
            $state = $bench->state();
            if (VatReturnState::Filed !== $state) {
                $faults[] = \sprintf('%s : déclaration %s.', $period->label(), mb_strtolower($state->label()));
                continue;
            }
            $gaps = VatReconciliation::gaps($bench->checks($bench->declared()));
            if ($gaps > 0) {
                $faults[] = \sprintf('%s : %d %s de cadrage avec les comptes.', $period->label(), $gaps, $gaps > 1 ? 'écarts' : 'écart');
            }
        }

        return $faults;
    }

    /** @return list<string>|null null when no bank journal moved in the window */
    private function bankFaults(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        $faults = [];
        $moved = false;
        foreach ($this->journals->findByType($dossier, JournalType::Bank) as $journal) {
            $statements = $this->statements->findLatestFirst($dossier, $journal);
            if ([] === $statements && 0 === $this->entries->countInJournal($journal)) {
                continue;
            }
            $moved = true;
            $until = null;
            foreach ($statements as $statement) {
                if ($statement->isReconciled() && (null === $until || $statement->getEndsOn() > $until)) {
                    $until = $statement->getEndsOn();
                }
            }
            if (null === $until) {
                $faults[] = \sprintf('%s : aucun relevé rapproché.', $journal->getCode());
            } elseif ($until < $to) {
                $faults[] = \sprintf('%s : rapproché jusqu’au %s seulement.', $journal->getCode(), FrenchFormat::date($until));
            }
        }

        return $moved ? $faults : null;
    }

    /** @return list<string>|null null when the month has no payslip */
    private function payrollFaults(Dossier $dossier, \DateTimeImmutable $month): ?array
    {
        if ([] === $this->payslips->findOfMonth($dossier, $month)) {
            return null;
        }
        $last = $this->payrollClosures->findLast($dossier)?->getMonth();
        if (null === $last || $last < $month) {
            return [\sprintf('La paie de %s n’est pas close.', FrenchFormat::period($month))];
        }
        if ([] === $this->standing($dossier, PayrollEntries::monthDocument($month))) {
            return [\sprintf('La paie de %s n’est pas comptabilisée (pièce %s).', FrenchFormat::period($month), PayrollEntries::monthDocument($month))];
        }

        return [];
    }
}
