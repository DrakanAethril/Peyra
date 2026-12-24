<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Accounting\JournalType;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Plausibility\DossierPlausibility;
use App\Service\Dossier\Build\Plausibility\PlausibilityFacts;
use App\Service\Dossier\Build\Plausibility\PlausibilityReport;
use App\Service\Dossier\Build\Plausibility\PlausibilityStock;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildValidation;
use App\Service\Dossier\Build\Validation\BuildValidator;
use App\Service\Dossier\DossierContext;
use App\Service\Inventory\Stock\StockLine;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Shared\Money;

/**
 * What a construction installed, read again from the documents it keeps: each installed chunk replayed through the
 * validator against those before it, in rank order - the pairs (chunk, preview) the plausibility report reads
 * (DossierPlausibility, step 10.5), and the snapshot the next chunk is validated against. A chunk that no longer passes
 * (a reference changed since) is a fault of Peyra, never silently dropped. Once months are assembled, the report reads
 * the template's ledger for them (step 10.8b): each bank's and till's balance at each assembled month's end, and the
 * provisional result to the last one - with, since step 10.Q, the months it covers out of the exercise's and the stock
 * it is corrected by (PlausibilityStock).
 */
final readonly class DossierBuildHistory
{
    public function __construct(
        private DossierBuildChunkRepository $chunks,
        private BuildReferencesReader $references,
        private BuildValidator $validator,
        private DossierContext $context,
        private LedgerReader $ledger,
        private JournalRepository $journals,
        private ExerciseRepository $exercises,
        private StockReader $stock,
    ) {
    }

    /** The references with the construction's installed chunks accepted, and its count of chunks received. */
    public function references(DossierBuild $build): BuildReferences
    {
        $documents = array_map(static fn (array $pair): BuildDocument => $pair[0], $this->pairs($build));

        return $this->snapshot($build)->withConstruction($documents, $this->chunks->countReceived($build));
    }

    /** The references of a construction before any of its chunks: with the copy it prolongs, if it prolongs one. */
    public function snapshot(DossierBuild $build): BuildReferences
    {
        $base = $build->getBase();

        return $this->references->read($build->getTemplate())->withBase(null === $base ? null : BuildBase::fromArray($base));
    }

    /** @return list<array{0: BuildDocument, 1: BuildPreview}> its installed chunks and their previews, by rank */
    public function pairs(DossierBuild $build): array
    {
        $base = $this->snapshot($build);
        $pairs = [];
        $accepted = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            $validation = $this->validator->validate($chunk->getJson(), $base->withConstruction($accepted, \count($accepted)));
            if (!$validation->isAccepted() || null === $validation->document || null === $validation->preview) {
                throw new \LogicException(\sprintf('The installed chunk %d of construction %d no longer passes: %s', $chunk->getRank(), (int) $build->getId(), null === $validation->refusal ? '' : $validation->refusal->message));
            }
            $accepted[] = $validation->document;
            $pairs[] = [$validation->document, $validation->preview];
        }

        return $pairs;
    }

    /**
     * The chunk being installed, validated again against the chunks installed before it: the document the installation
     * writes and the preview whose derived accounts and balancing it reads (nothing computed twice).
     *
     * @throws DossierBuildInstallFailed when it no longer passes (a reference changed since it was received)
     */
    public function installable(DossierBuild $build, DossierBuildChunk $chunk): BuildValidation
    {
        $documents = array_map(static fn (array $pair): BuildDocument => $pair[0], $this->pairs($build));
        $validation = $this->validator->validate($chunk->getJson(), $this->snapshot($build)->withConstruction($documents, \count($documents)));
        if (!$validation->isAccepted() || null === $validation->document || null === $validation->preview) {
            throw new DossierBuildInstallFailed(\sprintf('Le morceau n° %d ne passe plus le validateur : %s', $chunk->getRank(), null === $validation->refusal ? '' : $validation->refusal->message));
        }

        return $validation;
    }

    public function report(DossierBuild $build): PlausibilityReport
    {
        return DossierPlausibility::report($this->facts($build));
    }

    /** The report the construction would have with that chunk added - what `dossier_validate` answers, nothing kept. */
    public function reportWith(DossierBuild $build, BuildDocument $document, BuildPreview $preview): PlausibilityReport
    {
        return DossierPlausibility::report($this->facts($build, [[$document, $preview]]));
    }

    /**
     * The figures the plausibility report reads (and `dossier_get` hands out): the chunks' previews, then the ledger's.
     *
     * @param list<array{0: BuildDocument, 1: BuildPreview}> $more a chunk validated and not kept, read after the others
     */
    public function facts(DossierBuild $build, array $more = []): PlausibilityFacts
    {
        $pairs = [...$this->pairs($build), ...$more];
        $base = $build->getBase();
        if (null !== $base) {
            // A prolongation's company is its copy's: its names, its third parties and its date are read from there.
            array_unshift($pairs, [BuildBase::fromArray($base)->company, new BuildPreview()]);
        }
        $facts = PlausibilityFacts::from($pairs);
        $months = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            $months = [...$months, ...$chunk->getAssembled()];
        }
        if ([] !== $months) {
            $template = $build->getTemplate();
            $facts = $this->context->within($template, fn (): PlausibilityFacts => $this->withLedger($template, $facts, $months));
        }

        return $facts;
    }

    /** @param list<string> $months the months assembled (« 2026-01 ») */
    private function withLedger(Dossier $template, PlausibilityFacts $facts, array $months): PlausibilityFacts
    {
        sort($months);
        $accounts = [];
        foreach ([...$this->journals->findByType($template, JournalType::Bank), ...$this->journals->findByType($template, JournalType::Cash)] as $journal) {
            $account = $journal->getCounterpartAccount();
            if (null !== $account) {
                $accounts[$account->getNumber()] = $account;
            }
        }
        $cash = [];
        $last = null;
        foreach ($months as $month) {
            $last = min((new \DateTimeImmutable($month.'-01'))->modify('last day of this month'), $template->getDossierDate());
            $start = $this->ledger->exerciseStart($template, $last);
            foreach ($accounts as $number => $account) {
                $cash[$month][$number] = $this->ledger->accountBalance($account, $start, $last, EntryScope::WithDrafts)->balance();
            }
        }
        if (null === $last) {
            return $facts->withLedger($cash, null);
        }
        $exercise = $this->exercises->findAt($template, $last);
        $start = $exercise?->getStartsOn() ?? $this->ledger->exerciseStart($template, $last);
        $result = Money::zero();
        $booked = false;
        $closingInLedger = Money::zero();
        foreach ($this->ledger->trialBalance($template, $start, $last, EntryScope::WithDrafts) as $row) {
            $number = $row->account->getNumber();
            if (\in_array($number[0], ['6', '7'], true)) {
                $result = $result->minus($row->totals->balance());
            }
            $booked = $booked || (str_starts_with($number, '603') && !$row->totals->balance()->isZero());
            if (self::isStock($number)) {
                $closingInLedger = $closingInLedger->plus($row->totals->balance());
            }
        }
        if (null === $exercise || null === $start) {
            return $facts->withLedger($cash, $result);
        }

        return $facts->withLedger($cash, $result, $this->stockOf($template, $facts, $start, $last, $booked ? $closingInLedger : null), self::monthsBetween($start, $last), self::monthsBetween($start, $exercise->getEndsOn()));
    }

    /**
     * The stock the report corrects its figures with (step 10.Q): the à-nouveaux of the stock accounts, the Stocks
     * module's value before the months covered and at the last day - the latter kept only when an inventory of that
     * month (`stock_count`) counted it, or when the ledger books the variation (`$booked`, its stock accounts then).
     */
    private function stockOf(Dossier $template, PlausibilityFacts $facts, \DateTimeImmutable $start, \DateTimeImmutable $last, ?Money $booked): PlausibilityStock
    {
        $opening = Money::zero();
        foreach ($this->ledger->trialBalance($template, $start, $start, EntryScope::WithDrafts) as $row) {
            if (self::isStock($row->account->getNumber())) {
                $opening = $opening->plus($row->totals->balance());
            }
        }
        $first = [] === $facts->coveredMonths ? null : new \DateTimeImmutable($facts->coveredMonths[0].'-01');
        // The opening's stock enters on the exercise's first day: a window that starts with the exercise starts with it.
        $window = null === $first || $first <= $start ? $opening : $this->stockValue($template, $first->modify('-1 day'));
        $atLast = $this->stockValue($template, $last);
        $month = $last->format('Y-m');
        $closing = $booked ?? (\in_array($month, $facts->countedMonths, true) ? $atLast : null);

        return new PlausibilityStock($opening, $window, $closing, $month, null !== $booked, $opening->isPositive() || $window->isPositive() || $atLast->isPositive());
    }

    private function stockValue(Dossier $template, \DateTimeImmutable $at): Money
    {
        return Money::sum(array_map(static fn (StockLine $line): Money => $line->position->value, $this->stock->state($template, $at)));
    }

    /** A stock account: class 3, its impairments (39) apart. */
    private static function isStock(string $number): bool
    {
        return '3' === $number[0] && !str_starts_with($number, '39');
    }

    /** The calendar months from one day's to another's, both counted (« 2026-01-01 » to « 2026-03-31 »: 3). */
    private static function monthsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
    }
}
