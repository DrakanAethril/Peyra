<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Check;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\Exercise;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Tax\VatReturnState;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Tax\VatFilingRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Consultation\Brouillard;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Fec\FecExport;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Assets\FixedAssetPlans;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Banking\Reconciliation\ReconciliationBoard;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Dossier\Build\Construction\DossierBuildHistory;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;
use App\Service\Dossier\DossierContext;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Mission\Correction\BuiltMissionChecks;
use App\Service\Payroll\Declaration\DsnStatements;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Vat\VatReconciliation;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * The automatic check of a construction « Avec Claude » (conception § 17.5.6, step 10.10): its nine lines, read through
 * the same services as the screens - the ledger, the VAT returns, the payslips' controls and the DSN's preparatory state,
 * the bank reconciliation, the stock and the fixed assets' plans, the missions' answer keys -, then the exercise closed
 * as a student would close it (the date carried to its end, the dotations, the corporate tax, the brouillard validated,
 * the closing at the level « Aucun filet », where refusals alone stop it), its FEC and its financial statements read on
 * the closed books. All of it inside one rehearsal (DossierRehearsal): nothing of it stays in the template.
 *
 * What the scenario's end state leaves undone on purpose is no fault: the brouillard from `brouillard_from`, the returns of
 * `vat_left`, the statements from `unreconciled_from`, the payslips a mission's `intended_fault` makes wrong. A line that
 * cannot be read (a door throws) is red with what it said, logged at error level: that is a fault of Peyra.
 */
final readonly class DossierBuildCheck
{
    public const string ENTRIES = 'entries';
    public const string VAT = 'vat';
    public const string PAYROLL = 'payroll';
    public const string BANK = 'bank';
    public const string ASSETS = 'assets';
    public const string MISSIONS = 'missions';
    public const string CLOSING = 'closing';
    public const string FEC = 'fec';
    public const string STATEMENTS = 'statements';

    private const array LABELS = [
        self::ENTRIES => 'Écritures',
        self::VAT => 'TVA',
        self::PAYROLL => 'Paie',
        self::BANK => 'Banque',
        self::ASSETS => 'Stocks, immobilisations',
        self::MISSIONS => 'Missions',
        self::CLOSING => 'Clôture répétée',
        self::FEC => 'FEC',
        self::STATEMENTS => 'Liasse',
    ];

    public function __construct(
        private ManagerRegistry $registry,
        private DossierRehearsal $rehearsal,
        private DossierContext $context,
        private DossierBuildHistory $history,
        private DossierBuildChunkRepository $chunks,
        private ExerciseRepository $exercises,
        private EntryRepository $entries,
        private AccountRepository $accounts,
        private JournalRepository $journals,
        private LedgerReader $ledger,
        private VatReturns $vat,
        private VatFilingRepository $filings,
        private PayslipBook $payslips,
        private DsnStatements $dsn,
        private BankStatementRepository $statements,
        private ReconciliationBoard $reconciliation,
        private StockReader $stock,
        private FixedAssetRepository $assets,
        private FixedAssetPlans $plans,
        private FixedAssetPostings $dotations,
        private CorporateTaxReturns $corporateTax,
        private Brouillard $brouillard,
        private Closings $closings,
        private FecExport $fec,
        private FinancialStatementsReader $financialStatements,
        private BuiltMissionChecks $missions,
        private AssistanceLevels $levels,
        private LoggerInterface $logger,
    ) {
    }

    public function check(DossierBuild $build, \DateTimeImmutable $now): BuildCheckResult
    {
        $facts = $this->facts($build);
        $templateId = (int) $build->getTemplate()->getId();
        $authorId = (int) $build->getAuthor()->getId();

        $lines = $this->rehearsal->within(function () use ($facts, $templateId, $authorId, $now): array {
            $lines = [];
            // « Missions » rehearses each gift in a nested transaction it rolls back: « Clôture » finds the template as it was.
            foreach ([self::ENTRIES, self::VAT, self::PAYROLL, self::BANK, self::ASSETS, self::MISSIONS, self::CLOSING, self::FEC, self::STATEMENTS] as $code) {
                $lines[] = $this->line($code, $templateId, function (Dossier $template, Exercise $exercise) use ($code, $facts, $authorId, $now): array {
                    return match ($code) {
                        self::ENTRIES => [$this->entriesFaults($template, $exercise, $facts), null],
                        self::VAT => $this->vatFaults($template, $facts),
                        self::PAYROLL => $this->payrollFaults($template, $exercise, $facts),
                        self::BANK => $this->bankFaults($template, $facts),
                        self::ASSETS => $this->assetFaults($template, $exercise),
                        self::MISSIONS => [] === $facts->missions ? [[], 'Aucune mission.'] : [$this->missions->faults((int) $template->getId(), $facts->missions, $authorId, $now), null],
                        self::CLOSING => [$this->closingFaults($template, $exercise, $authorId, $now), null],
                        self::FEC => [$this->fecFaults($template, $exercise), null],
                        self::STATEMENTS => $this->statementFaults($template),
                    };
                });
            }

            return $lines;
        });

        return new BuildCheckResult($lines, $now);
    }

    /**
     * One line, read in the template's context; a line whose reading throws is red with what it said.
     *
     * @param \Closure(Dossier, Exercise): array{list<string>, ?string} $read
     */
    private function line(string $code, int $templateId, \Closure $read): BuildCheckLine
    {
        if (!$this->manager()->isOpen()) {
            $this->registry->resetManager();
        }
        $template = $this->manager()->find(Dossier::class, $templateId) ?? throw new \LogicException('The template is checked.');
        try {
            [$faults, $note] = $this->context->within($template, function () use ($template, $read): array {
                $exercise = $this->exercises->findAt($template, $template->getDossierDate()) ?? throw new \LogicException('The template’s date falls in an exercise.');

                return $read($template, $exercise);
            });
        } catch (\Throwable $exception) {
            $this->logger->error('Automatic check of template {template}, line {line}: {message}', ['template' => $templateId, 'line' => $code, 'message' => $exception->getMessage(), 'exception' => $exception]);
            $faults = ['Le contrôle n’a pas pu se faire : '.$exception->getMessage()];
            $note = null;
        }

        return new BuildCheckLine($code, self::LABELS[$code], $faults, $note);
    }

    /** What the construction's documents say the check reads: its end state, its intended faults, its missions. */
    private function facts(DossierBuild $build): BuildCheckFacts
    {
        $brouillardFrom = null;
        $unreconciledFrom = null;
        $vatLeft = [];
        $intended = [];
        foreach ($this->history->pairs($build) as [$document]) {
            $chunk = $document->chunk;
            if ($chunk instanceof ScenarioChunk) {
                $state = $chunk->endState();
                $brouillardFrom = $state?->optionalDate('brouillard_from');
                $unreconciledFrom = $state?->optionalDate('unreconciled_from');
                $left = $state?->raw()['vat_left'] ?? [];
                $vatLeft = array_values(array_filter(\is_array($left) ? $left : [], 'is_string'));
            } elseif ($chunk instanceof OpeningChunk || $chunk instanceof PayrollChunk) {
                foreach ($chunk->intendedFaults as $month => $byEmployee) {
                    foreach ($byEmployee as $number => $key) {
                        $intended[$month.'|'.$number] = $key;
                    }
                }
            }
        }
        $missions = [];
        foreach ($this->chunks->findInstalled($build) as $installed) {
            $missions += $installed->getMissions();
        }

        return new BuildCheckFacts($brouillardFrom, $vatLeft, $unreconciledFrom, $intended, $missions);
    }

    /** @return list<string> */
    private function entriesFaults(Dossier $template, Exercise $exercise, BuildCheckFacts $facts): array
    {
        $faults = [];
        $early = array_filter($this->entries->findDrafts(), static fn (Entry $entry): bool => null === $facts->brouillardFrom || $entry->getEntryDate() < $facts->brouillardFrom);
        $count = \count($early);
        if ($count > 0) {
            $faults[] = null === $facts->brouillardFrom
                ? \sprintf('%d %s au brouillard, et le scénario n’y en laisse aucune (`end_state.brouillard_from`).', $count, $count > 1 ? 'écritures restent' : 'écriture reste')
                : \sprintf('%d %s d’avant le %s au brouillard : le scénario n’y laisse que celles du %s et après.', $count, $count > 1 ? 'écritures datées restent' : 'écriture datée reste', FrenchFormat::date($facts->brouillardFrom), FrenchFormat::date($facts->brouillardFrom));
        }

        $debit = Money::zero();
        $credit = Money::zero();
        foreach ($this->ledger->accountTotals($template, $exercise->getStartsOn(), $template->getDossierDate(), EntryScope::WithDrafts) as $totals) {
            $debit = $debit->plus($totals->debit);
            $credit = $credit->plus($totals->credit);
        }
        if ($debit->cents !== $credit->cents) {
            $faults[] = \sprintf('La balance n’est pas équilibrée : %s au débit, %s au crédit.', FrenchFormat::amount($debit), FrenchFormat::amount($credit));
        }

        // A third party's balance is what its unlettered lines leave when every complete letter group balances.
        $rows = $this->manager()->createQueryBuilder()
            ->select('a.number AS account', 't.code AS party', 'l.letter AS letter', 'SUM(l.debit) AS debit', 'SUM(l.credit) AS credit')
            ->from(EntryLine::class, 'l')
            ->join('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->where('l.letter IS NOT NULL')
            ->groupBy('a.number', 't.code', 'l.letter')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $letter = \is_string($row['letter'] ?? null) ? $row['letter'] : '';
            if ('' === $letter || mb_strtoupper($letter) !== $letter) {
                continue; // a partial group (small letters) is not balanced by definition
            }
            $gap = self::cents($row['debit'] ?? 0) - self::cents($row['credit'] ?? 0);
            if (0 !== $gap) {
                $faults[] = \sprintf('Le lettrage %s du compte %s%s ne s’équilibre pas (%s d’écart) : le solde du tiers n’est plus celui de ses factures non lettrées.', $letter, \is_string($row['account'] ?? null) ? $row['account'] : '', \is_string($row['party'] ?? null) ? ' ('.$row['party'].')' : '', FrenchFormat::amount(Money::cents(abs($gap))));
            }
        }

        return $faults;
    }

    /** @return array{list<string>, ?string} */
    private function vatFaults(Dossier $template, BuildCheckFacts $facts): array
    {
        $rows = $this->vat->periods($template);
        if ([] === $rows) {
            return [[], 'Aucune déclaration de TVA.'];
        }
        $faults = [];
        foreach ($rows as $row) {
            $period = $row['period'];
            if ($period->end >= $template->getDossierDate() || \in_array($period->start->format('Y-m'), $facts->vatLeft, true)) {
                continue; // not over at the dossier's date, or left to the student
            }
            if (VatReturnState::Filed !== $row['state']) {
                $faults[] = \sprintf('%s : la déclaration est « %s », et le scénario ne la laisse pas à faire (`end_state.vat_left`).', $period->label(), mb_strtolower($row['state']->label()));
                continue;
            }
            $bench = $this->vat->workbench($template, $period);
            $gaps = VatReconciliation::gaps($bench->checks($bench->declared()));
            if ($gaps > 0) {
                $faults[] = \sprintf('%s : la CA3 ne se cadre pas sur les comptes 4456 et 4457 (%d %s).', $period->label(), $gaps, $gaps > 1 ? 'écarts' : 'écart');
            }
            $filing = null === $row['return'] ? null : $this->filings->findOfReturn($row['return']);
            if (null !== $filing && $filing->getAmountDue() > 0 && !$filing->isPaid()) {
                $faults[] = \sprintf('%s : la déclaration est déposée mais pas payée.', $period->label());
            }
        }

        return [$faults, null];
    }

    /** @return array{list<string>, ?string} */
    private function payrollFaults(Dossier $template, Exercise $exercise, BuildCheckFacts $facts): array
    {
        $date = $template->getDossierDate();
        $end = $date->modify('last day of this month') == $date ? $date->modify('first day of this month') : $date->modify('first day of previous month');
        $faults = [];
        $paid = false;
        for ($month = $exercise->getStartsOn()->modify('first day of this month'); $month <= $end; $month = $month->modify('first day of next month')) {
            $employees = $this->payslips->employeesOf($template, $month);
            if ([] === $employees) {
                continue;
            }
            $paid = true;
            $label = FrenchFormat::period($month);
            $payslips = $this->payslips->payslipsOf($template, $month);
            foreach ($employees as $employee) {
                $payslip = $payslips[(int) $employee->getId()] ?? null;
                if (null === $payslip || !$payslip->isValidated()) {
                    $faults[] = \sprintf('Le bulletin de %s (%s) n’est pas validé.', $employee->getFullName(), $label);
                    continue;
                }
                $controls = $this->payslips->standingControls($payslip);
                $intended = isset($facts->intended[$month->format('Y-m').'|'.$employee->getRegistrationNumber()]);
                if (null !== $controls && $controls->faults() > 0 && !$intended) {
                    $faults[] = \sprintf('Le bulletin de %s (%s) a %d %s en défaut au niveau B, et aucune mission ne déclare cet écart (`intended_fault`).', $employee->getFullName(), $label, $controls->faults(), $controls->faults() > 1 ? 'contrôles' : 'contrôle');
                }
            }
            $closed = $this->payslips->lastClosed($template)?->getMonth();
            if (null === $closed || $closed < $month) {
                $faults[] = \sprintf('La paie de %s n’est pas close.', $label);
            } elseif ([] === $this->standing($template, PayrollEntries::monthDocument($month))) {
                $faults[] = \sprintf('Le journal de paie de %s n’a pas son écriture (pièce %s).', $label, PayrollEntries::monthDocument($month));
            }
            foreach ($this->dsn->of($template, $month)->controls as $control) {
                if (!$control->holds) {
                    $faults[] = \sprintf('DSN de %s : %s - %s', $label, $control->label, $control->finding);
                }
            }
        }

        return [$faults, $paid ? null : 'Aucune paie.'];
    }

    /** @return array{list<string>, ?string} */
    private function bankFaults(Dossier $template, BuildCheckFacts $facts): array
    {
        $before = $facts->unreconciledFrom ?? $template->getDossierDate()->modify('+1 day');
        $faults = [];
        $moved = false;
        foreach ($this->journals->findByType($template, JournalType::Bank) as $journal) {
            $statements = $this->statements->findLatestFirst($template, $journal);
            if ([] === $statements) {
                if ($this->entries->countInJournal($journal) > 0) {
                    $moved = true;
                    $faults[] = \sprintf('%s : des écritures, aucun relevé.', $journal->getCode());
                }
                continue;
            }
            $moved = true;
            foreach (array_reverse($statements) as $statement) {
                if ($statement->getEndsOn() >= $before) {
                    continue;
                }
                if (!$statement->isReconciled()) {
                    $faults[] = \sprintf('%s : le relevé %s n’est pas rapproché, et le scénario le veut rapproché (`end_state.unreconciled_from`).', $journal->getCode(), $statement->getTitle());
                    continue;
                }
                $gap = $this->reconciliation->report($statement, $this->reconciliation->books($statement))->gap();
                if (!$gap->isZero()) {
                    $faults[] = \sprintf('%s : au %s, la trésorerie des écritures ne rejoint pas celle du relevé %s (%s d’écart).', $journal->getCode(), FrenchFormat::date($statement->getEndsOn()), $statement->getTitle(), FrenchFormat::amount($gap->abs()));
                }
            }
        }

        return [$faults, $moved ? null : 'Aucune banque.'];
    }

    /** @return array{list<string>, ?string} */
    private function assetFaults(Dossier $template, Exercise $exercise): array
    {
        $faults = [];
        $date = $template->getDossierDate();
        $start = $exercise->getStartsOn();
        $balances = [];
        foreach ($this->accounts->findPlan($template) as $account) {
            $balances[(int) $account->getId()] = $account->getNumber();
        }
        $byNumber = [];
        foreach ($this->ledger->accountTotals($template, $start, $date, EntryScope::WithDrafts) as $id => $totals) {
            $number = $balances[$id] ?? '';
            $byNumber[$number] = ($byNumber[$number] ?? Money::zero())->plus($totals->balance());
        }

        $tracked = false;
        foreach ($this->stock->state($template, $date) as $line) {
            $tracked = true;
            if ($line->position->quantity->isNegative()) {
                $faults[] = \sprintf('Le stock de %s est négatif au %s (%s).', $line->article->getCode(), FrenchFormat::date($date), (string) $line->position->quantity);
            }
        }
        if ($tracked) {
            $articles = Money::sum(array_map(static fn ($line): Money => $line->position->value, $this->stock->state($template, $start)));
            // Work in progress (33, 34) is never an article - Peyra has no production. Finished goods (35) are articles in
            // a template that keeps them so (the demonstration), opening lines in a construction (DECISIONS 10.6b): no
            // article names its account, so the stock squares with 31, 32 and 37, or with 35 too (step 10.R1).
            $merchandise = Money::zero();
            $finished = Money::zero();
            foreach ($byNumber as $number => $balance) {
                if (1 === preg_match('/^3[127]/', (string) $number)) {
                    $merchandise = $merchandise->plus($balance);
                } elseif (str_starts_with((string) $number, '35')) {
                    $finished = $finished->plus($balance);
                }
            }
            $books = $merchandise->plus($finished);
            if ($articles->cents !== $merchandise->cents && $articles->cents !== $books->cents) {
                $faults[] = \sprintf('Au %s, le stock des articles vaut %s et les comptes de stock %s.', FrenchFormat::date($start), FrenchFormat::amount($articles), FrenchFormat::amount($finished->isZero() ? $merchandise : $books));
            }
        }

        $gross = [];
        $depreciation = [];
        $assets = $this->assets->findByDossier($template);
        foreach ($assets as $asset) {
            if ($asset->getAcquiredOn() > $date || $asset->isDisposedBy($date)) {
                continue;
            }
            $plan = $this->plans->plan($template, $asset);
            if (null !== $plan->fault) {
                $faults[] = \sprintf('Le plan d’amortissement de %s ne se calcule pas : %s', $asset->getCode(), $plan->fault);
                continue;
            }
            $number = $asset->getAccount()->getNumber();
            $gross[$number] = ($gross[$number] ?? Money::zero())->plus($asset->getCost());
            $depreciationAccount = $asset->getDepreciationAccount()?->getNumber();
            if (null !== $depreciationAccount && $asset->getInServiceOn() < $start) {
                $depreciation[$depreciationAccount] = ($depreciation[$depreciationAccount] ?? Money::zero())->plus($plan->cumulativeAt($start->modify('-1 day')));
            }
        }
        foreach ($gross as $number => $amount) {
            $book = $byNumber[$number] ?? Money::zero();
            if ($book->cents !== $amount->cents) {
                $faults[] = \sprintf('Le compte %s vaut %s, et les fiches d’immobilisation qui y sont portées %s.', $number, FrenchFormat::amount($book), FrenchFormat::amount($amount));
            }
        }
        foreach ($depreciation as $number => $amount) {
            $book = ($byNumber[$number] ?? Money::zero())->negated();
            if ($book->cents !== $amount->cents) {
                $faults[] = \sprintf('Les amortissements cumulés au %s valent %s au compte %s, et %s selon les plans des fiches.', FrenchFormat::date($start->modify('-1 day')), FrenchFormat::amount($book), $number, FrenchFormat::amount($amount));
            }
        }

        return [$faults, !$tracked && [] === $assets ? 'Ni stock suivi ni immobilisation.' : null];
    }

    /**
     * The exercise closed as a student would: the date carried to its end, the dotations, the corporate tax when the
     * exercise owes some, the brouillard validated, the closing at « Aucun filet ».
     *
     * @return list<string>
     */
    private function closingFaults(Dossier $template, Exercise $exercise, int $authorId, \DateTimeImmutable $now): array
    {
        $author = $template->getOwner();
        if ((int) $author->getId() !== $authorId) {
            throw new \LogicException('A construction’s template is its author’s.');
        }
        $template->moveDate($exercise->getEndsOn(), $now);
        $this->manager()->flush();
        $faults = [];
        $dotations = $this->dotations->postDotations($template, $author);
        foreach ($dotations->errors as $error) {
            $faults[] = 'Dotations : '.$error;
        }
        $this->manager()->flush();
        $bench = $this->corporateTax->workbench($template, $exercise, true);
        $proposal = null === $bench ? null : $this->corporateTax->taxProposal($template, $bench);
        if (null !== $proposal) {
            foreach ($this->corporateTax->post($template, $proposal, $author)->errors as $error) {
                $faults[] = 'Impôt sur les sociétés : '.$error;
            }
            $this->manager()->flush();
        }
        $this->corporateTax->reset();
        $drafts = array_map(static fn (Entry $entry): int => (int) $entry->getId(), $this->entries->findDrafts());
        if ([] !== $drafts) {
            $outcome = $this->brouillard->validate($template, $drafts, $author);
            if (null !== $outcome->fault || $outcome->held > 0) {
                $faults[] = 'Brouillard : '.($outcome->fault ?? \sprintf('%d écriture(s) retenue(s).', $outcome->held));
            }
            $this->manager()->flush();
        }
        if ([] !== $faults) {
            return $faults;
        }
        try {
            $this->closings->rehearse($template, $exercise, $author, Assistance::at($this->levels->for($template)));
        } catch (ClosingRefused $refused) {
            return array_map(static fn (string $error): string => 'Clôture refusée : '.$error, $refused->reasons);
        }

        return [];
    }

    /** @return list<string> */
    private function fecFaults(Dossier $template, Exercise $exercise): array
    {
        $file = $this->fec->of($template, $exercise);
        $faults = [];
        foreach ($file->report->findings as $finding) {
            $faults[] = (null === $finding->line ? '' : 'ligne '.$finding->line.' : ').$finding->message;
        }
        if ([] === $faults && !$file->report->isConform()) {
            $faults[] = 'L’export de l’exercice n’est pas conforme.';
        }

        return \array_slice($faults, 0, 10);
    }

    /** @return array{list<string>, ?string} */
    private function statementFaults(Dossier $template): array
    {
        $reading = $this->financialStatements->read($template, EntryScope::Validated);
        if (!$reading->isAvailable()) {
            return [[(string) $reading->unavailable], null];
        }
        $report = $reading->report();
        $faults = [];
        if (!$report->isBalanced()) {
            $faults[] = \sprintf('Le bilan ne s’équilibre pas : %s d’écart entre l’actif et le passif.', FrenchFormat::amount($report->gap()->abs()));
        }
        // The result post carries the year's net result plus what the 12 accounts still hold: a previous result the
        // template has not allocated yet is a state of the dossier, not a fault - it is said, never counted.
        $net = $report->netResult()->amount;
        $note = null;
        foreach ($report->layout->liabilityPosts as $post) {
            if ($post->result) {
                $waiting = $report->post($post->code)->gross->minus($net);
                if (!$waiting->isZero()) {
                    $note = \sprintf('Un résultat antérieur de %s attend son affectation (comptes 12).', FrenchFormat::amount($waiting));
                }
            }
        }

        return [$faults, $note];
    }

    /** @return list<Entry> the entries of a pièce still standing - neither a reversal nor reversed */
    private function standing(Dossier $template, string $document): array
    {
        return array_values(array_filter(
            $this->entries->findByDocumentReference($template, $document),
            fn (Entry $entry): bool => EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry),
        ));
    }

    private static function cents(mixed $value): int
    {
        return \is_int($value) ? $value : (\is_string($value) && is_numeric($value) ? (int) $value : 0);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
