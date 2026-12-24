<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Closing\InventoryWork;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Audit\AuditAction;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Closing\InventoryWorkState;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Closing\InventoryWorkRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Entry\GridDrafts;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Assets\FixedAssetAccounts;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Audit\AuditTrail;
use App\Service\Closing\Inventory\Assistant\InventoryAssistant;
use App\Service\Closing\Inventory\Assistant\StocksAssistant;
use App\Service\Document\Processing\PieceCheck;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Document\Processing\ProposedEntryCheck;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The one door of the inventory work (step 3.5; design-ux.md § 3.2 « Travaux d'inventaire »): it
 * keeps each cycle's hypotheses (InventoryWork, a line of the dossier's trail at each save), gathers
 * what the cycles' pure assistants read (InventoryContext), and hands the entry an assistant computes
 * to AccountingGateway - never writes it -, as the fixed assets do (FixedAssetPostings): « Proposer »
 * shows it and the person passes it to the brouillard, « Comptabiliser » too (the cycle is a gesture
 * of its own screen), « Laisser saisir » shows the journal to enter it in. A cycle's entry goes to the
 * general journal under its pièce (`INV-REG-2026`), on the exercise's last day - the reversals on its
 * first (`EXT-2026`) -, and is never proposed before the dossier's date reaches that day; what was
 * passed is read from the books by that pièce, whoever wrote it, so that a student entering it by hand
 * at « Aucun filet » sees the cycle done.
 *
 * The exercise is InventoryExercise's. Runs inside the dossier's context; the caller flushes.
 *
 * @phpstan-import-type Line from InventoryRows
 */
final class InventoryWorks
{
    private const array VAT_RATES = ['normal', 'intermediate', 'reduced', 'super_reduced'];

    /** @var array<string, InventoryAssistant> */
    private array $assistants = [];

    /** @param iterable<InventoryAssistant> $assistants */
    public function __construct(
        #[AutowireIterator('app.inventory_assistant')] iterable $assistants,
        private readonly ExerciseRepository $exercises,
        private readonly InventoryWorkRepository $works,
        private readonly AccountRepository $accounts,
        private readonly ThirdPartyRepository $thirdParties,
        private readonly JournalRepository $journals,
        private readonly EntryRepository $entries,
        private readonly FixedAssetRepository $fixedAssets,
        private readonly LedgerReader $ledger,
        private readonly RegulatoryReader $regulatory,
        private readonly StockReader $stock,
        private readonly AccountingGateway $gateway,
        private readonly ProposedEntryCheck $entryCheck,
        private readonly AuditTrail $auditTrail,
        private readonly EntityManagerInterface $entityManager,
    ) {
        foreach ($assistants as $assistant) {
            $this->assistants[$assistant->kind()->value] = $assistant;
        }
    }

    public function exercise(Dossier $dossier): ?Exercise
    {
        return InventoryExercise::of($this->exercises->findByDossier($dossier), $dossier->getDossierDate());
    }

    public function assistant(InventoryWorkKind $kind): InventoryAssistant
    {
        return $this->assistants[$kind->value] ?? throw new \LogicException(\sprintf('No assistant for the cycle "%s".', $kind->value));
    }

    public function behaviour(Dossier $dossier): AccountingBehaviour
    {
        return $this->gateway->behaviourFor($dossier, AccountingModule::Closing);
    }

    /** The day the cycle's entry is dated: the exercise's first for the reversals, its last otherwise. */
    public static function day(Exercise $exercise, InventoryWorkKind $kind): \DateTimeImmutable
    {
        return InventoryWorkKind::Reversals === $kind ? $exercise->getStartsOn() : $exercise->getEndsOn();
    }

    public static function document(Exercise $exercise, InventoryWorkKind $kind): string
    {
        return $kind->document($exercise->getCode());
    }

    public function context(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind): InventoryContext
    {
        $plan = [];
        foreach ($this->accounts->findPlan($dossier) as $account) {
            $plan[$account->getNumber()] = $account;
        }
        $lookup = new FixedAssetAccounts(static fn (string $number): ?Account => $plan[$number] ?? null);
        $opening = [];
        $byId = [];
        foreach ($plan as $account) {
            $byId[(int) $account->getId()] = $account->getNumber();
        }
        foreach ($this->ledger->openingTotals($dossier, $exercise->getStartsOn(), $exercise->getEndsOn(), EntryScope::WithDrafts) as $id => $totals) {
            if (isset($byId[$id])) {
                $opening[$byId[$id]] = $totals->balance();
            }
        }
        $parties = null;
        $thirdPartyOf = function (string $code) use ($dossier, &$parties): ?InventoryParty {
            if (null === $parties) {
                $parties = [];
                foreach ($this->thirdParties->findByDossier($dossier) as $thirdParty) {
                    $party = new InventoryParty($thirdParty->getCode(), $thirdParty->getName(), $thirdParty->getAccount()?->getNumber(), $thirdParty->getAuxiliaryCode(), ThirdPartyKind::Customer === $thirdParty->getKind(), ThirdPartyKind::Supplier === $thirdParty->getKind());
                    $parties[$thirdParty->getCode()] = $party;
                    if (null !== $thirdParty->getAuxiliaryCode()) {
                        $parties[$thirdParty->getAuxiliaryCode()] = $party;
                    }
                }
            }

            return $parties[mb_strtoupper($code)] ?? null;
        };

        return new InventoryContext(
            $exercise->getStartsOn(),
            $exercise->getEndsOn(),
            static fn (string $number): string => $lookup->nearest($number),
            $opening,
            $thirdPartyOf,
            InventoryWorkKind::Receivables === $kind ? $this->vatRates($exercise->getDossier(), $exercise->getEndsOn()) : [],
            InventoryWorkKind::Stocks === $kind ? $this->stockValue($dossier, $exercise->getEndsOn()) : null,
            InventoryWorkKind::Reversals === $kind ? $this->linesToReverse($dossier, $exercise) : [],
            InventoryWorkKind::Stocks === $kind ? $this->stocks($dossier, $exercise, $byId) : [],
        );
    }

    /**
     * What each stock account holds at the end of the exercise, the stocks' own entry and its reversals left out.
     *
     * @param array<int, string> $numbers account numbers by id
     *
     * @return array<array-key, Money>
     */
    private function stocks(Dossier $dossier, Exercise $exercise, array $numbers): array
    {
        $stocks = [];
        foreach ($this->ledger->accountTotals($dossier, $exercise->getStartsOn(), $exercise->getEndsOn(), EntryScope::WithDrafts) as $id => $totals) {
            $number = $numbers[$id] ?? '';
            if (null !== StocksAssistant::variation($number)) {
                $stocks[$number] = $totals->balance();
            }
        }
        foreach ($this->entries($dossier, self::document($exercise, InventoryWorkKind::Stocks)) as $entry) {
            foreach ($entry->getLines() as $line) {
                $number = $line->getAccount()->getNumber();
                if (isset($stocks[$number])) {
                    $stocks[$number] = $stocks[$number]->minus($line->getDebit())->plus($line->getCredit());
                }
            }
        }

        return $stocks;
    }

    /**
     * The cycle's hypotheses: its own, else for the loans those of the latest earlier inventory (they
     * carry over), else for the stocks a line per stock account that opened on a balance.
     *
     * @return list<Line>
     */
    public function lines(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind, InventoryContext $context): array
    {
        $work = $this->works->findOne($dossier, $exercise, $kind);
        if (null === $work && InventoryWorkKind::Loans === $kind) {
            $work = $this->works->findLatestUpTo($dossier, $kind, $exercise->getStartsOn());
        }
        if (null === $work) {
            return InventoryWorkKind::Stocks === $kind ? StocksAssistant::startingLines($context) : [];
        }
        $fields = $this->assistant($kind)->fields($context);

        return array_map(static fn (array $line): array => InventoryRows::complete($fields, $line), $work->getLines());
    }

    /** Whether the cycle's hypotheses were saved for this exercise (the dashboard's « Aucune donnée »). */
    public function hasHypotheses(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind): bool
    {
        $work = $this->works->findOne($dossier, $exercise, $kind) ?? (InventoryWorkKind::Loans === $kind ? $this->works->findLatestUpTo($dossier, $kind, $exercise->getStartsOn()) : null);

        return null !== $work && [] !== $work->getLines();
    }

    /**
     * « Enregistrer »: the lines of the form, read and checked whole; nothing is kept while one is wrong.
     *
     * @param list<array<string, string>> $posted
     *
     * @return array{lines: list<Line>, errors: array<int, array<string, string>>}
     */
    public function save(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind, array $posted, User|string $actor): array
    {
        $assistant = $this->assistant($kind);
        $context = $this->context($dossier, $exercise, $kind);
        $read = InventoryRows::read($assistant->fields($context), $posted);
        $errors = $read['errors'];
        foreach ($assistant->check($context, $read['lines']) as $index => $faults) {
            $errors[$index] = [...$faults, ...$errors[$index] ?? []];
        }
        if ([] !== $errors) {
            return ['lines' => $read['lines'], 'errors' => $errors];
        }
        $work = $this->works->findOne($dossier, $exercise, $kind);
        if (null === $work) {
            $work = new InventoryWork($dossier, $exercise, $kind);
            $this->entityManager->persist($work);
        }
        $work->record($read['lines']);
        $this->auditTrail->inDossier($dossier, AuditAction::InventoryWorkChanged, $actor, \sprintf('Travaux d’inventaire %s, %s : %d ligne(s) enregistrée(s).', $exercise->getCode(), mb_strtolower($kind->label()), \count($read['lines'])), ['dossier' => $dossier->getId(), 'exercise' => $exercise->getCode(), 'kind' => $kind->value]);

        return ['lines' => $read['lines'], 'errors' => []];
    }

    public function computation(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind): InventoryComputation
    {
        $context = $this->context($dossier, $exercise, $kind);

        return $this->assistant($kind)->compute($context, $this->lines($dossier, $exercise, $kind, $context));
    }

    /** The general journal the cycles' entries go to: the dossier's first « opérations diverses » one. */
    public function journal(Dossier $dossier): ?Journal
    {
        return $this->journals->findByType($dossier, JournalType::General)[0] ?? null;
    }

    /**
     * The entry of a cycle, once the dossier's date has reached its day: null when the assistant computes
     * no line, or the dossier has no general journal.
     */
    public function proposal(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind, InventoryComputation $computation): ?PieceProposal
    {
        $day = self::day($exercise, $kind);
        $journal = $this->journal($dossier);
        if ($computation->isEmpty() || null === $journal || $dossier->getDossierDate() < $day) {
            return null;
        }
        $label = InventoryWorkKind::Reversals === $kind ? 'Extournes au '.FrenchFormat::date($day) : $kind->label().' au '.FrenchFormat::date($day);

        return new PieceProposal($journal->getCode(), $day->format('Y-m-d'), self::document($exercise, $kind), $label, $computation->lines);
    }

    /** @return list<Entry> every entry of that pièce, by date, whoever wrote it */
    public function entries(Dossier $dossier, string $document): array
    {
        return $this->entries->findByDocumentReference($dossier, $document);
    }

    /** @return list<Entry> the entries of that pièce still standing - neither a reversal nor reversed */
    public function standing(Dossier $dossier, string $document): array
    {
        return array_values(array_filter(
            $this->entries($dossier, $document),
            fn (Entry $entry): bool => EntryOrigin::Reversal !== $entry->getOrigin() && null === $this->entries->findReversalOf($entry),
        ));
    }

    public function check(Dossier $dossier, PieceProposal $proposal): PieceCheck
    {
        return $this->entryCheck->check($dossier, $proposal);
    }

    /** « Passer l'écriture au brouillard »: the cycle's entry, through the gateway, unless one of its pièce stands. */
    public function post(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind, User|string $actor): PieceCheck
    {
        $proposal = $this->proposal($dossier, $exercise, $kind, $this->computation($dossier, $exercise, $kind));
        if (null === $proposal || AccountingBehaviour::LetEnter === $this->behaviour($dossier) || [] !== $this->standing($dossier, $proposal->document)) {
            throw new \LogicException('This inventory entry is not posted from here.');
        }
        $check = $this->check($dossier, $proposal);
        if (!$check->isWritable() || null === $check->grid) {
            return $check;
        }
        try {
            $this->gateway->record($dossier, new EntryProposal(AccountingModule::Closing, $check->grid->draft, $proposal->document), $actor);
        } catch (EntryRefused $refused) {
            $check->errors = [...$check->errors, ...$refused->errors];

            return $check;
        }
        $check->posted = true;

        return $check;
    }

    /**
     * The dashboard: one line per cycle, the reversals first when there is a previous exercise, the
     * dotations of the fixed assets last. A cycle is « Passée » once an entry of its pièce stands; else,
     * when the assistant calculates for this person, « À passer » or « Rien à passer » by what it
     * computes, and when it does not (« Aucun filet »), « À faire » once hypotheses are kept; a cycle
     * without hypotheses is « Aucune donnée ».
     *
     * @return list<InventoryBoardRow>
     */
    public function board(Dossier $dossier, Exercise $exercise, bool $calculates): array
    {
        $rows = [];
        $previous = $this->exercises->findAt($dossier, $exercise->getStartsOn()->modify('-1 day'));
        foreach (InventoryWorkKind::cases() as $kind) {
            if (InventoryWorkKind::Reversals === $kind && null === $previous) {
                continue;
            }
            $document = self::document($exercise, $kind);
            $computation = $calculates || InventoryWorkKind::Reversals === $kind ? $this->computation($dossier, $exercise, $kind) : null;
            $kept = InventoryWorkKind::Reversals === $kind ? !$computation?->isEmpty() : $this->hasHypotheses($dossier, $exercise, $kind);
            $amount = null === $computation ? null : array_sum(array_map(static fn ($line): int => $line->debit, $computation->lines));
            $state = match (true) {
                [] !== $this->standing($dossier, $document) => InventoryWorkState::Posted,
                !$kept => InventoryWorkKind::Reversals === $kind ? InventoryWorkState::Nothing : InventoryWorkState::Empty,
                null === $computation || !$calculates => InventoryWorkState::ToDo,
                $computation->isEmpty() => InventoryWorkState::Nothing,
                default => InventoryWorkState::ToPost,
            };
            $rows[] = new InventoryBoardRow($kind->label(), $kind->description(), $document, $state, $calculates ? $amount : null, 'app_inventory_work', $kind->value);
        }
        $dotations = FixedAssetPostings::dotationDocument($exercise->getEndsOn());
        $rows[] = new InventoryBoardRow(
            'Dotations aux amortissements',
            'Dotations de l’exercice aux amortissements et aux dépréciations des immobilisations (Immobilisations › Dotations).',
            $dotations,
            [] !== $this->standing($dossier, $dotations) ? InventoryWorkState::Posted : ([] === $this->fixedAssets->findByDossier($dossier) ? InventoryWorkState::Empty : ($calculates ? InventoryWorkState::ToPost : InventoryWorkState::ToDo)),
            null,
            'app_assets_dotations',
            null,
        );

        return $rows;
    }

    /** @return list<string> the VAT rates of the millésime at the day (« 20 », « 5.5 »), the normal rate first */
    private function vatRates(Dossier $dossier, \DateTimeImmutable $day): array
    {
        $snapshot = $this->regulatory->of($dossier)->at($day);
        if (!$snapshot->has('fiscal.vat.rates')) {
            return [];
        }
        $rates = [];
        foreach (self::VAT_RATES as $name) {
            try {
                $rates[] = (string) $snapshot->decimal('fiscal.vat.rates', $name)->strippedOfTrailingZeros();
            } catch (MissingRegulatoryValue) {
                continue;
            }
        }

        return $rates;
    }

    /** What the état du stock of the followed articles is worth at the day, null when none is followed. */
    private function stockValue(Dossier $dossier, \DateTimeImmutable $day): ?Money
    {
        $lines = $this->stock->state($dossier, $day);

        return [] === $lines ? null : Money::sum(array_map(static fn ($line): Money => $line->position->value, $lines));
    }

    /**
     * The lines of the previous exercise's entries reversed at this one's opening: its accruals, accrued
     * interest and conversion differences, their pièces still standing.
     *
     * @return list<array{document: string, line: \App\Service\Accounting\Entry\GridLine}>
     */
    private function linesToReverse(Dossier $dossier, Exercise $exercise): array
    {
        $previous = $this->exercises->findAt($dossier, $exercise->getStartsOn()->modify('-1 day'));
        if (null === $previous) {
            return [];
        }
        $lines = [];
        foreach (InventoryWorkKind::cases() as $kind) {
            if (!$kind->isReversedAtOpening()) {
                continue;
            }
            $document = self::document($previous, $kind);
            foreach ($this->standing($dossier, $document) as $entry) {
                foreach (GridDrafts::linesOf($entry, null) as $line) {
                    $lines[] = ['document' => $document, 'line' => $line];
                }
            }
        }

        return $lines;
    }
}
