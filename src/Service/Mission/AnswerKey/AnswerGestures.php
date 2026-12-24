<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Payroll\Employee;
use App\Entity\Sales\SalesDocument;
use App\Enum\Accounting\JournalType;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Closing\InventoryWorkState;
use App\Enum\Document\AnomalyNature;
use App\Enum\Document\AnomalyOutcome;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Payroll\SocialFilingNature;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Document\DocumentRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Consultation\Brouillard;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Document\PieceAnomaly;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\BuildGesture;
use App\Service\Dossier\Demo\DemoCostStudies;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\Demo\DemoYearMissionFile;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Filing\ReportedLeave;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialFilingOutcome;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesPosting;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use App\Service\SqlLab\SqlQueryFailed;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The gestures an answer key is played with (conception § 17.3.5, step 10.1), each through the door its screen uses -
 * the same for a student's play: the month's VAT (VatReturns, VatSettlements, VatFilings), the dotations
 * (FixedAssetPostings), the inventory (InventoryWorks), a sales invoice (SalesDocuments, SalesPosting), the corporate tax (CorporateTaxReturns), « Valider le
 * brouillard » (Brouillard), the closing (Closings) - named by a word -, and the payroll's - the fiche (EmployeeSheet),
 * « Fin de contrat » (EmployeeExits), the « Éléments du mois » card read by its own rules then « Calculer » and « Valider »
 * (PayslipBook), « Clore le mois » and « Passer l'écriture au brouillard » (PayrollPosting), the deposits on the simulated
 * social portal (SocialFilings) - written as
 * DemoPayrollMissionFile reads them; and a mission's pièces processed as their answer key says (PieceProcessing). Played
 * by the demonstration's missions and exams, and - as `peyra-dossier/1` writes them (playBuilt(), step 10.9) - by a
 * construction's missions: `process_pieces` (each row's pièce, its lines on the answer's accounts, or set aside), the
 * inventory's hypotheses typed into their assistants before its entries are posted, a cost study (DemoCostStudies) and
 * the queries of the `query` tasks (SqlQueries, on the dossier's pedagogical base).
 *
 * @phpstan-import-type PayrollGesture from DemoPayrollMissionFile
 * @phpstan-import-type LiquidationGesture from DemoYearMissionFile
 * @phpstan-import-type SaleGesture from DemoYearMissionFile
 * @phpstan-import-type CyclesGesture from DemoYearMissionFile
 * @phpstan-import-type EntryGesture from DemoYearMissionFile
 * @phpstan-import-type PostInvoiceGesture from DemoYearMissionFile
 * @phpstan-import-type TypedGesture from DemoYearMissionFile
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 * @phpstan-import-type PayrollTerms from DemoPayrollMissionFile
 * @phpstan-import-type PayrollNir from DemoPayrollMissionFile
 * @phpstan-import-type PayrollDsn from DemoPayrollMissionFile
 * @phpstan-import-type PayrollEvent from DemoPayrollMissionFile
 */
final readonly class AnswerGestures
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AssistanceLevels $levels,
        private VatReturns $vatReturns,
        private VatSettlements $vatSettlements,
        private VatFilings $vatFilings,
        private FixedAssetPostings $fixedAssets,
        private InventoryWorks $inventory,
        private CorporateTaxReturns $corporateTax,
        private Brouillard $brouillard,
        private EntryRepository $entries,
        private Closings $closings,
        private EmployeeSheet $employees,
        private EmployeeRepository $employeeRepository,
        private EmployeeExits $exits,
        private PayslipBook $book,
        private PayrollPosting $posting,
        private PayrollStatementsReader $statements,
        private SickPayProposals $sickPay,
        private PiecePreparation $preparation,
        private PieceProcessing $processing,
        private DocumentRepository $documents,
        private DemoCostStudies $costStudies,
        private SqlQueries $sqlQueries,
        private SqlDatabaseFile $databases,
        private JournalRepository $journals,
        private ArticleRepository $articles,
        private SalesDocuments $salesDocuments,
        private SalesPosting $salesPosting,
        private SocialFilings $socialFilings,
        private Ledger $ledger,
    ) {
    }

    /**
     * A mission's gestures as `peyra-dossier/1` writes them (conception § 17.3.5, step 10.9), in their order, inside the
     * dossier's context; each refusal thrown with `$origin` and the gesture. `$taskKeys` turns the document's task keys
     * into the mission's (MissionSheet gives each task a key of its own: they are read by the tasks' order).
     *
     * @param list<BuildGesture>    $gestures
     * @param array<string, string> $taskKeys
     */
    public function playBuilt(Dossier $dossier, Mission $mission, array $gestures, array $taskKeys, User $actor, \DateTimeImmutable $now, string $origin): void
    {
        foreach ($gestures as $i => $gesture) {
            $where = $origin.'['.$i.']';
            match ($gesture->kind) {
                BuildGestureKind::ProcessPieces => $this->processRows($dossier, $gesture->data->records('pieces'), $actor, $where),
                BuildGestureKind::Hire, BuildGestureKind::Terms, BuildGestureKind::Exit, BuildGestureKind::PayrollMonth => $this->play($dossier, [$gesture->payroll ?? throw new \LogicException('A payroll gesture is read.')], $actor, $now, $where),
                BuildGestureKind::Inventory => $this->hypotheses($dossier, $gesture->data, $actor, $where),
                BuildGestureKind::CostStudy => $this->costStudies->write($dossier, $gesture->costStudy ?? throw new \LogicException('A cost study is read.'), $actor, $where.' : cost_study'),
                BuildGestureKind::Queries => $this->queries($dossier, $mission, $gesture->data->table('queries'), $taskKeys, $actor, $where),
                default => null,
            };
            if (\in_array($gesture->kind, [BuildGestureKind::Vat, BuildGestureKind::Dotations, BuildGestureKind::Inventory, BuildGestureKind::CorporateTax, BuildGestureKind::Validate, BuildGestureKind::Close], true)) {
                $this->play($dossier, [$gesture->kind->value], $actor, $now, $where);
            }
            $this->entityManager->flush();
        }
    }

    /**
     * The gestures in their order, inside the dossier's context, each flushed; a refusal of a door is thrown with
     * `$origin` (the file they come from), the gesture and what the screen would have said.
     *
     * @param list<string|PayrollGesture|TypedGesture> $gestures
     */
    public function play(Dossier $dossier, array $gestures, User|string $actor, \DateTimeImmutable $now, string $origin): void
    {
        $assistance = Assistance::at($this->levels->for($dossier));
        foreach ($gestures as $gesture) {
            if (\is_array($gesture)) {
                match ($gesture['kind']) {
                    'hire' => $this->hire($dossier, $gesture['drafts'], $assistance, $actor, $origin),
                    'terms' => $this->terms($dossier, $gesture, $actor, $origin),
                    'exit' => $this->leave($dossier, $gesture['number'], $gesture['draft'], $actor, $origin),
                    'payroll_month' => $this->month($dossier, $gesture, $assistance, $actor, $origin),
                    'nir' => $this->completeNir($dossier, $gesture, $actor, $origin),
                    'dsn' => $this->fileDsn($dossier, $gesture, $actor, $origin),
                    'event' => $this->reportEvent($dossier, $gesture, $actor, $origin),
                    'liquidation' => $this->liquidation($dossier, $gesture, $actor, $origin),
                    'sale' => $this->sale($dossier, $gesture, $actor, $origin),
                    'entry' => $this->entry($dossier, $gesture, $actor, $origin),
                    'post_invoice' => $this->postInvoice($dossier, $gesture, $actor, $origin),
                    'inventory_cycles' => $this->cycles($dossier, $gesture, $actor, $origin),
                };
            } else {
                match ($gesture) {
                    'vat' => $this->vat($dossier, $actor, $origin),
                    'dotations' => $this->fail($origin, 'dotations', $this->fixedAssets->postDotations($dossier, $actor)->errors),
                    'inventory' => $this->inventory($dossier, $actor, $origin),
                    'corporate_tax' => $this->corporateTax($dossier, $actor, $origin),
                    'validate' => $this->validate($dossier, $actor, $origin),
                    'close' => $this->close($dossier, $actor, $now),
                    default => throw new \InvalidArgumentException($origin.' : geste inconnu : '.$gesture),
                };
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A mission's pièces in their order of arrival, processed as their answer key says: a second arrival set aside, every
     * other posted with its right entry.
     *
     * @param list<Document> $pieces
     */
    public function processPieces(array $pieces, User|string $actor): void
    {
        foreach ($pieces as $document) {
            if (null !== $document->getDuplicateOf()) {
                $this->setAside($document, $actor);
            } else {
                $this->post($document, $this->preparation->answerKey($document)->proposal, $actor);
            }
        }
    }

    /**
     * `process_pieces`: each row takes the next arrived pièce of its supplier and number - a doublon's second arrival for
     * a row that sets aside, the first otherwise -, set aside or posted with its answer key's entry, each line on the
     * account the row gives it.
     *
     * @param list<BuildRecord> $rows
     */
    private function processRows(Dossier $dossier, array $rows, User|string $actor, string $where): void
    {
        $arrived = array_reverse($this->documents->findByDossier($dossier));
        $taken = [];
        foreach ($rows as $k => $row) {
            $supplier = $row->text('supplier');
            $number = $row->text('number');
            $aside = $row->has('set_aside') && $row->bool('set_aside');
            $document = null;
            foreach ([$aside, !$aside] as $duplicate) {
                $document ??= array_find($arrived, static fn (Document $candidate): bool => !isset($taken[spl_object_id($candidate)]) && $supplier === $candidate->getThirdParty()?->getCode() && $number === $candidate->getNumber() && $duplicate === (null !== $candidate->getDuplicateOf()));
            }
            if (null === $document) {
                throw new \InvalidArgumentException(\sprintf('%s : process_pieces : la pièce %s du fournisseur %s n’est pas arrivée (rang %d).', $where, $number, $supplier, $k));
            }
            $taken[spl_object_id($document)] = true;
            if ($aside) {
                $this->setAside($document, $actor);
                continue;
            }
            // An error slipped into the reading is corrected in the fields, as the student does: else the answer key's own
            // copy shows it missed and the construction's check stays red (recette 10.17).
            $this->preparation->correctReading($document);
            $proposal = $this->preparation->answerKey($document)->proposal;
            $accounts = $row->texts('accounts');
            if (null !== $proposal && [] !== $accounts) {
                $lines = $proposal->lines;
                foreach ($accounts as $l => $account) {
                    $line = $lines[$l] ?? null;
                    if (null !== $line && $line->account !== $account) {
                        if (self::lineFamily($line->account) !== self::lineFamily($account)) {
                            throw new \InvalidArgumentException(\sprintf('%s : process_pieces : la pièce %s (rang %d) : la ligne %d de l’écriture proposée est sur %s, « %s » n’y va pas. `accounts` suit les lignes de l’écriture proposée (une ligne de charge par compte, les lignes de la facture d’un même compte réunies, puis la TVA, puis le tiers), pas les lignes de la facture.', $where, $number, $k, $l + 1, $line->account, $account));
                        }
                        $lines[$l] = new GridLine($account, '', $line->label, $line->debit, $line->credit, $line->due, $line->analytic);
                    }
                }
                $proposal = new PieceProposal($proposal->journal, $proposal->date, $proposal->document, $proposal->label, $lines, $proposal->basis);
            }
            $this->post($document, $proposal, $actor);
        }
    }

    /**
     * What a line of an entry is for, as `accounts` may change it: the VAT (44…), the third party (40…, 41… or an
     * auxiliary code), or the rest (the charge, the fixed asset…) - an account is corrected within its family only.
     */
    private static function lineFamily(string $account): string
    {
        return match (true) {
            str_starts_with($account, '44') => 'vat',
            1 !== preg_match('/^\d/', $account), str_starts_with($account, '40'), str_starts_with($account, '41') => 'party',
            default => 'other',
        };
    }

    /**
     * The inventory's hypotheses of a gesture `inventory`, typed into each cycle's assistant as its form posts them (the
     * amounts in cents by the cycle's own columns), before its entries are posted.
     */
    private function hypotheses(Dossier $dossier, BuildRecord $data, User $actor, string $where): void
    {
        $works = [];
        foreach (['accruals' => InventoryWorkKind::Accruals, 'stocks' => InventoryWorkKind::Stocks, 'receivables' => InventoryWorkKind::Receivables] as $key => $kind) {
            if ($data->has($key)) {
                $works[] = [$kind, $data->records($key)];
            }
        }
        if ([] === $works) {
            return;
        }
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to inventory.');
        foreach ($works as [$kind, $lines]) {
            $fields = $this->inventory->assistant($kind)->fields($this->inventory->context($dossier, $exercise, $kind));
            $posted = [];
            foreach ($lines as $line) {
                $typed = [];
                foreach ($line->raw() as $name => $value) {
                    $typed['third_party' === $name ? 'thirdParty' : (string) $name] = \is_scalar($value) ? (string) $value : '';
                }
                foreach ($fields as $field) {
                    if (isset($typed[$field->key]) && \in_array($field->type, [InventoryFieldType::Amount, InventoryFieldType::Hundredths], true)) {
                        $typed[$field->key] = (string) Money::euros($typed[$field->key])->cents;
                    }
                }
                $posted[] = $typed;
            }
            $saved = $this->inventory->save($dossier, $exercise, $kind, $posted, $actor);
            if ([] !== $saved['errors']) {
                throw new \InvalidArgumentException(\sprintf('%s : inventory : %s : %s', $where, $kind->value, json_encode($saved['errors'], \JSON_UNESCAPED_UNICODE)));
            }
            $this->entityManager->flush();
        }
    }

    /**
     * `queries`: each query run on the dossier's pedagogical base, saved with its result and joined to its task, as the SQL
     * tool saves it; one SQLite refuses is a refusal.
     *
     * @param array<array-key, mixed> $queries by the document's task key
     * @param array<string, string>   $taskKeys
     */
    private function queries(Dossier $dossier, Mission $mission, array $queries, array $taskKeys, User $actor, string $where): void
    {
        $titles = [];
        foreach ($mission->getTasks() as $task) {
            $titles[$task['key']] = $task['title'];
        }
        $path = $this->databases->write($dossier);
        try {
            foreach ($queries as $task => $text) {
                $key = $taskKeys[(string) $task] ?? throw new \LogicException('No task '.$task.'.');
                $sql = \is_string($text) ? $text : '';
                try {
                    $result = SqlDatabaseFile::run($path, $sql);
                } catch (SqlQueryFailed $failed) {
                    throw new \InvalidArgumentException(\sprintf('%s : queries : la requête de la tâche « %s » : %s', $where, $task, $failed->getMessage()), previous: $failed);
                }
                $saved = $this->sqlQueries->save($dossier, null, mb_substr($titles[$key] ?? (string) $task, 0, 120), $sql, $result->toArray(), $key, $actor);
                if ([] !== $saved['errors']) {
                    throw new \InvalidArgumentException(\sprintf('%s : queries : la requête de la tâche « %s » : %s', $where, $task, implode(' ', $saved['errors'])));
                }
            }
        } finally {
            @unlink($path);
        }
    }

    /** A doublon set aside: « Même facture que celle arrivée la veille », rejected. */
    public function setAside(Document $document, User|string $actor): void
    {
        $this->processing->reportAnomaly($document, new PieceAnomaly(AnomalyNature::Duplicate, 'Même facture que celle arrivée la veille.', AnomalyOutcome::Reject, $document->getDossier()->getDossierDate()), $actor);
        $this->entityManager->flush();
    }

    /** A pièce posted with that entry, as « Enregistrer » does; one that does not post is a fault. */
    public function post(Document $document, ?PieceProposal $entry, User|string $actor): void
    {
        $check = null === $entry ? null : $this->processing->post($document, $entry, $actor);
        if (null === $check || !$check->posted) {
            throw new \LogicException(\sprintf('La pièce %s ne s’enregistre pas : %s', (string) $document->getNumber(), implode(' ', $check->errors ?? ['aucune écriture proposée.'])));
        }
    }

    /** The month of the dossier's date: its return prepared, its liquidation passed, then - once the month is over - filed and paid on the portal. */
    private function vat(Dossier $dossier, User|string $actor, string $origin): void
    {
        $period = $this->vatReturns->period($dossier, $dossier->getDossierDate()->modify('first day of this month')) ?? throw new \LogicException('The month is a period of VAT.');
        $bench = $this->vatReturns->workbench($dossier, $period);
        // As the screen refuses to prepare a return over entries still in the brouillard (step 10.Q, the user's decision
        // of 2026-12-12): the return would leave them out without a word.
        $drafts = \count($bench->reading->drafts);
        if ($drafts > 0) {
            $this->fail($origin, 'vat', [VatReturns::draftsSentence($drafts, $period), 'Dans le corrigé, joue le geste `validate` avant `vat`.']);
        }
        $this->fail($origin, 'vat', $this->vatReturns->record($dossier, $bench, $bench->computation->values, true, false, $actor));
        $bench = $this->vatReturns->workbench($dossier, $period);
        $proposal = $this->vatSettlements->liquidation($dossier, $bench);
        $liquidation = $proposal?->entry;
        if (null === $liquidation) {
            // A month with nothing to liquidate (often: the mission dated in the month after the one it means) is the
            // answer's fault, said in a sentence the model can act on - never « une erreur de Peyra ».
            $this->fail($origin, 'vat', [$proposal->fault ?? 'Aucune écriture de liquidation n’est proposée.', \sprintf('Le geste déclare la CA3 du mois de la date de la mission (%s) : pour la TVA d’un mois, datez la mission du dernier jour de ce mois.', mb_strtolower($period->label()))]);

            return;
        }
        $check = $this->vatSettlements->record($dossier, $liquidation, $actor);
        $this->fail($origin, 'vat', $check->posted ? [] : $check->errors);
        $this->entityManager->flush();
        // The portal takes a return once its period is over: December's, in January.
        if ($dossier->getDossierDate() <= $period->end) {
            return;
        }
        $filing = $this->vatFilings->file($dossier, $bench, $actor);
        if (\is_array($filing)) {
            $this->fail($origin, 'vat', array_map(static fn (PortalFault $fault): string => $fault->motive, $filing));
        } else {
            $this->vatFilings->pay($dossier, $filing, $bench, $actor);
        }
    }

    /**
     * The liquidation of the dossier's month typed by hand, through the door the proposed one is written by.
     *
     * @param LiquidationGesture $gesture
     */
    private function liquidation(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $period = $this->vatReturns->period($dossier, $dossier->getDossierDate()->modify('first day of this month')) ?? throw new \LogicException('The month is a period of VAT.');
        $journal = $this->journals->findByType($dossier, JournalType::General)[0] ?? throw new \LogicException('A general journal.');
        $label = 'Liquidation de la TVA '.mb_strtolower($period->label());
        $lines = array_map(static fn (array $line): GridLine => new GridLine($line['account'], '', $label, $line['debit'], $line['credit']), $gesture['lines']);
        $check = $this->vatSettlements->record($dossier, new PieceProposal($journal->getCode(), $period->end->format('Y-m-d'), VatSettlements::document($period), $label, $lines), $actor);
        $this->fail($origin, 'liquidation', $check->posted ? [] : $check->errors);
    }

    /**
     * A sales invoice as the fiche saves it: drafted, validated, its entry passed to the brouillard (under
     * « Comptabiliser » the validation wrote it).
     *
     * @param SaleGesture $gesture
     */
    private function sale(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $draft = new SalesDocumentDraft();
        [$draft->customer, $draft->date, $draft->reference, $draft->vatOnReceipts] = [$gesture['customer'], $gesture['date'], $gesture['reference'], $gesture['onReceipts']];
        $rows = [];
        foreach ($gesture['lines'] as $line) {
            $article = $this->articles->findOneByCode($dossier, $line['article']) ?? throw $this->refused($origin, 'sale', ['article' => 'Article inconnu : '.$line['article']]);
            $rows[] = ['article' => $line['article'], 'designation' => $article->getDesignation(), 'unit' => $article->getUnit(), 'quantity' => str_replace('.', ',', $line['quantity']), 'unitPrice' => FrenchFormat::amount(Money::cents($line['price'])), 'discount' => '', 'rate' => $line['rate']];
        }
        $draft->readLines($rows);
        $fields = $this->salesDocuments->check($draft, $dossier, SalesDocumentType::Invoice) ?? throw $this->refused($origin, 'sale', $draft->errors);
        $document = $this->salesDocuments->create($dossier, SalesDocumentType::Invoice, $fields, $actor);
        $this->entityManager->flush();
        $this->fail($origin, 'sale', $this->salesDocuments->validationRefusals($document));
        $this->salesDocuments->validate($document, $actor);
        if (null === $document->getEntry()) {
            $check = $this->salesPosting->post($document, $actor);
            $this->fail($origin, 'sale', $check->posted ? [] : $check->errors);
        }
    }

    /**
     * An entry typed by hand, through the Ledger like the grid's, left in the brouillard.
     *
     * @param EntryGesture $gesture
     */
    private function entry(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $lines = array_map(static fn (array $line): EntryLineDraft => new EntryLineDraft($line['account'], $line['thirdParty'], $gesture['label'], 0 === $line['debit'] ? null : Money::cents($line['debit']), 0 === $line['credit'] ? null : Money::cents($line['credit'])), $gesture['lines']);
        try {
            $this->ledger->draft($dossier, new EntryDraft($gesture['journal'], new \DateTimeImmutable($gesture['date']), $gesture['document'], $gesture['label'], $lines), $actor);
        } catch (EntryRefused $refusal) {
            throw $this->refused($origin, 'entry '.$gesture['document'], $refusal->errors);
        }
    }

    /**
     * « Comptabiliser » on a validated invoice's fiche.
     *
     * @param PostInvoiceGesture $gesture
     */
    private function postInvoice(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $document = $this->entityManager->getRepository(SalesDocument::class)->findOneBy(['number' => $gesture['number']])
            ?? throw $this->refused($origin, 'post_invoice', ['number' => 'Aucune facture ne porte le numéro '.$gesture['number'].'.']);
        $check = $this->salesPosting->post($document, $actor);
        $this->fail($origin, 'post_invoice', $check->posted ? [] : $check->errors);
    }

    /**
     * The named cycles of the inventory work posted; `stocks` types another final value first, as the person does who
     * values the stock differently from the hypotheses installed.
     *
     * @param CyclesGesture $gesture
     */
    private function cycles(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to inventory.');
        if ([] !== $gesture['stocks']) {
            $posted = array_map(static fn (array $stock): array => ['account' => $stock['account'], 'final' => (string) $stock['final'], 'impairment' => '0'], $gesture['stocks']);
            $saved = $this->inventory->save($dossier, $exercise, InventoryWorkKind::Stocks, $posted, $actor);
            $this->fail($origin, 'inventory stocks', array_map(static fn (array $error): string => (string) json_encode($error, \JSON_UNESCAPED_UNICODE), $saved['errors']));
            $this->entityManager->flush();
        }
        foreach ($gesture['cycles'] as $kind) {
            $this->fail($origin, 'inventory '.$kind->value, $this->inventory->post($dossier, $exercise, $kind, $actor)->errors);
            $this->entityManager->flush();
        }
    }

    /** Every cycle of the inventory with something to pass, through its assistant (the dotations apart). */
    private function inventory(Dossier $dossier, User|string $actor, string $origin): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to inventory.');
        $calculates = Assistance::at($this->levels->for($dossier))->calculatesInventory(false);
        foreach ($this->inventory->board($dossier, $exercise, $calculates) as $row) {
            $kind = null === $row->kind ? null : InventoryWorkKind::tryFrom($row->kind);
            if (InventoryWorkState::ToPost === $row->state && null !== $kind && InventoryWorkKind::Reversals !== $kind) {
                $this->fail($origin, 'inventory '.$kind->value, $this->inventory->post($dossier, $exercise, $kind, $actor)->errors);
            }
        }
    }

    private function corporateTax(Dossier $dossier, User|string $actor, string $origin): void
    {
        $exercise = $this->corporateTax->exercise($dossier) ?? throw new \LogicException('An exercise for the corporate tax.');
        $prefill = Assistance::at($this->levels->for($dossier))->prefillsTaxResult();
        $bench = $this->typeTaxResult($dossier, $exercise, $prefill, $actor, $origin);
        $proposal = $this->corporateTax->taxProposal($dossier, $bench) ?? throw new \LogicException('The tax of the exercise is proposed.');
        $this->fail($origin, 'corporate_tax', $this->corporateTax->post($dossier, $proposal, $actor)->errors);
        $this->entityManager->flush();
        // As a next request would: the books changed under the memoised workbench.
        $this->corporateTax->reset();
        // The tax passed, the profit (WA) and the tax reintegrated (I7) are typed again.
        $this->typeTaxResult($dossier, $exercise, $prefill, $actor, $origin);
    }

    /**
     * The 2058-A as the student reads it in the books: where the level leaves it to them, they type each
     * line the books give (review 3.9: the tax was posted beside an empty 2058-A, XN at 0).
     */
    private function typeTaxResult(Dossier $dossier, Exercise $exercise, bool $prefill, User|string $actor, string $origin): CorporateTaxWorkbench
    {
        $bench = $this->corporateTax->workbench($dossier, $exercise, $prefill) ?? throw new \LogicException('The corporate tax reads the statements.');
        if ($prefill) {
            return $bench;
        }
        $amounts = [];
        foreach ($bench->books as $code => $book) {
            $amounts[$code] = (string) $book->euros();
        }
        $this->fail($origin, 'corporate_tax', $this->corporateTax->save($dossier, $bench, $amounts, [], [], $actor));
        $this->entityManager->flush();
        $this->corporateTax->reset();

        return $this->corporateTax->workbench($dossier, $exercise, false) ?? throw new \LogicException('The corporate tax reads the statements.');
    }

    /** « Valider le brouillard », every draft ticked, through the screen's door; one held back is a fault. */
    private function validate(Dossier $dossier, User|string $actor, string $origin): void
    {
        $outcome = $this->brouillard->validate($dossier, array_map(static fn ($entry): int => (int) $entry->getId(), $this->entries->findDrafts()), $actor);
        $this->fail($origin, 'validate', array_values(array_filter([$outcome->fault, $outcome->held > 0 ? $outcome->held.' écriture(s) retenue(s) au brouillard.' : null])));
    }

    private function close(Dossier $dossier, User|string $actor, \DateTimeImmutable $now): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to close.');
        $this->closings->closeExercise($dossier, $exercise, $actor, Assistance::at($this->levels->for($dossier)), $now);
    }

    /** @param array<array-key, string> $errors */
    private function fail(string $origin, string $gesture, array $errors): void
    {
        if ([] !== $errors) {
            throw new \InvalidArgumentException($origin.' : '.$gesture.' : '.implode(' ', $errors));
        }
    }

    /**
     * « Nouveau salarié », then each later terms on the fiche, as EmployeeController checks them at the mission's level.
     *
     * @param list<EmployeeDraft> $drafts
     */
    private function hire(Dossier $dossier, array $drafts, Assistance $assistance, User|string $actor, string $origin): void
    {
        $employee = null;
        foreach ($drafts as $typed) {
            $draft = clone $typed;
            $fields = $this->employees->check($draft, $dossier, $employee, null === $employee && $assistance->requiresHiringDeclarationFields(), $assistance->refusesAgreementFaults())
                ?? throw $this->refused($origin, 'hire '.$draft->registrationNumber, $draft->errors);
            if (null === $employee) {
                $employee = $this->employees->create($dossier, $fields, $actor);
            } else {
                $this->employees->update($employee, $fields, $actor);
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A later row of the conditions, as the fiche saves it: the row in force on the day, its salary (and level) changed.
     *
     * @param PayrollTerms $row
     */
    private function terms(Dossier $dossier, array $row, User|string $actor, string $origin): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $row['number']) ?? throw $this->refused($origin, 'terms '.$row['number'], ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
        $draft->termsFrom = $row['from']->format('Y-m-d');
        $draft->baseSalary = $row['salary']->cents;
        $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
        $draft->classification = $row['classification'] ?? $draft->classification;
        $fields = $this->employees->check($draft, $dossier, $employee)
            ?? throw $this->refused($origin, 'terms '.$row['number'], $draft->errors);
        $this->employees->update($employee, $fields, $actor);
    }

    /** « Fin de contrat », saved (F10). */
    private function leave(Dossier $dossier, string $number, ExitDraft $typed, User|string $actor, string $origin): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $number) ?? throw $this->refused($origin, 'exit '.$number, ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = clone $typed;
        $fields = $this->exits->check($draft, $employee) ?? throw $this->refused($origin, 'exit '.$number, $draft->errors);
        $refusal = $this->exits->refusal($employee, $fields);
        if (null !== $refusal) {
            throw $this->refused($origin, 'exit '.$number, ['exitOn' => $refusal]);
        }
        $this->exits->record($employee, $fields, $actor);
    }

    /**
     * The NIR an employee's fiche lacked, saved on it as it stands.
     *
     * @param PayrollNir $gesture
     */
    private function completeNir(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $where = 'nir '.$gesture['number'];
        $employee = $this->employeeRepository->findOneByNumber($dossier, $gesture['number']) ?? throw $this->refused($origin, $where, ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = EmployeeDraft::of($employee, $employee->termsAt($dossier->getDossierDate()));
        $draft->nir = $gesture['nir'];
        $fields = $this->employees->check($draft, $dossier, $employee) ?? throw $this->refused($origin, $where, $draft->errors);
        $this->employees->update($employee, $fields, $actor);
    }

    /**
     * « Déposer la DSN » of a month, or « Annule et remplace » of the one in force.
     *
     * @param PayrollDsn $gesture
     */
    private function fileDsn(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $sheet = $this->socialFilings->sheet($dossier, $gesture['month']);
        $where = 'dsn '.$gesture['month']->format('Y-m');
        $this->expectReplacement($gesture['replaces'], null !== $sheet->current(), $origin, $where);
        $this->expectOutcome($this->socialFilings->file($dossier, $gesture['month'], $sheet->last()?->getNumber(), $actor), $gesture['rejected'], $origin, $where);
    }

    /**
     * An event reported, or « Annule et remplace » of the one in force about that employee; a return ends the last leave
     * accepted.
     *
     * @param PayrollEvent $gesture
     */
    private function reportEvent(Dossier $dossier, array $gesture, User|string $actor, string $origin): void
    {
        $typed = $gesture['draft'];
        $where = 'event '.$typed->nature->value.' '.$typed->employee;
        $events = $this->socialFilings->events($dossier);
        $leave = array_find(array_reverse($events->leaves()), static fn (ReportedLeave $leave): bool => $leave->employee === $typed->employee);
        $draft = clone $typed;
        $current = match ($typed->nature) {
            SocialFilingNature::EarlyReturn => $leave?->returnNumber,
            SocialFilingNature::ContractEnd => $events->endOf($typed->employee)?->getNumber(),
            default => $leave?->number,
        };
        $this->expectReplacement($gesture['replaces'], null !== $current, $origin, $where);
        if (SocialFilingNature::EarlyReturn === $typed->nature) {
            $draft->leave = $leave->number ?? '';
        } elseif ($gesture['replaces']) {
            $draft->filing = (string) $current;
        }
        $outcome = $this->socialFilings->report($dossier, $draft, $events->lastOf($typed->nature, $typed->employee)?->getNumber(), $actor);
        if ([] !== $draft->errors) {
            throw $this->refused($origin, $where, $draft->errors);
        }
        $this->expectOutcome($outcome, $gesture['rejected'], $origin, $where);
    }

    private function expectReplacement(bool $asked, bool $standing, string $origin, string $where): void
    {
        if ($asked !== $standing) {
            throw $this->refused($origin, $where, ['replace' => $asked ? 'Aucun dépôt en vigueur à remplacer.' : 'Un dépôt est déjà en vigueur : « replace » l’annule et le remplace.']);
        }
    }

    /** A deposit kept by the portal as the gesture says: accepted, or rejected when it asks for a rejection. */
    private function expectOutcome(SocialFilingOutcome $outcome, bool $rejected, string $origin, string $where): void
    {
        if (null === $outcome->filing || $outcome->already) {
            throw $this->refused($origin, $where, ['deposit' => $outcome->refusal ?? 'le dépôt ne part pas. '.self::said($outcome->anomalies)]);
        }
        if ($rejected === $outcome->filing->isAccepted()) {
            throw $this->refused($origin, $where, ['deposit' => $rejected ? 'le portail l’accepte, un rejet était attendu.' : 'le portail le rejette. '.self::said($outcome->filing->getAnomalies())]);
        }
    }

    /** @param list<SocialAnomaly> $anomalies */
    private static function said(array $anomalies): string
    {
        return implode(' ', array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value.' : '.$anomaly->motive, $anomalies));
    }

    /**
     * The month of pay open: each payslip's card read by its rules, calculated and validated at the mission's level, the
     * month closed, then its entry passed to the brouillard - by the closing itself under « Comptabiliser ».
     *
     * @param PayrollMonth $gesture
     */
    private function month(Dossier $dossier, array $gesture, Assistance $assistance, User|string $actor, string $origin): void
    {
        $month = $this->book->month($dossier);
        $where = 'payroll_month '.$gesture['month']->format('Y-m');
        if ($month != $gesture['month']) {
            throw $this->refused($origin, $where, ['month' => 'Le mois de paie ouvert est '.$month->format('Y-m').'.']);
        }
        $plan = $this->book->plan($dossier);
        $employees = $this->book->employeesOf($dossier, $month);
        $paid = array_map(static fn ($employee): string => $employee->getRegistrationNumber(), $employees);
        $strangers = array_diff(array_keys($gesture['typed'] + $gesture['removed'] + $gesture['forced']), $paid);
        if ([] !== $strangers) {
            throw $this->refused($origin, $where, ['elements' => 'Ce mois ne paie pas '.implode(', ', $strangers).'.']);
        }
        foreach ($employees as $employee) {
            $number = $employee->getRegistrationNumber();
            $last = PayslipBook::lastEntries($employee, $month, $plan, $this->book->annualBonus($employee, $month));
            $fields = PayslipElementFields::of($plan, $last);
            $typed = $gesture['typed'][$number] ?? [];
            $offered = array_map(static fn ($field): string => $field->key(), $fields);
            foreach (array_keys($typed) as $key) {
                if (1 === preg_match('/^(quantity|amount|rate)\./', $key) && !\in_array($key, $offered, true)) {
                    throw $this->refused($origin, $where.' '.$number, [$key => 'La carte « Éléments du mois » n’a pas ce champ.']);
                }
            }
            $read = PayslipElementsRules::read($fields, PayslipElementFields::takesPaidLeave($plan), $typed, $last, $this->book->publicHolidays($employee, $month));
            if (null === $read['elements']) {
                throw $this->refused($origin, $where.' '.$number, $read['errors']);
            }
            $elements = $read['elements'];
            if (\in_array($number, $gesture['propose'], true)) {
                $elements = $this->proposed($employee, $month, $elements, $plan, $origin, $where.' '.$number);
            }
            $adjustments = new PayslipAdjustments($gesture['removed'][$number] ?? [], forced: $gesture['forced'][$number] ?? []);
            $calculation = $this->book->calculate($employee, $month, $elements, $plan, $adjustments);
            if (null !== $calculation['refusal']) {
                throw $this->refused($origin, $where.' '.$number, ['calculation' => $calculation['refusal']]);
            }
            $payslip = $this->book->record($employee, $month, $elements, $adjustments);
            $this->entityManager->flush();
            $refusal = $this->book->validate($payslip, $actor, $assistance);
            if (null !== $refusal) {
                throw $this->refused($origin, $where.' '.$number, ['validation' => $refusal]);
            }
            $this->entityManager->flush();
        }
        $refusal = $this->book->close($dossier, $actor);
        if (null !== $refusal) {
            throw $this->refused($origin, $where, ['close' => $refusal]);
        }
        $this->entityManager->flush();
        $statements = $this->statements->of($dossier, $month);
        $this->posting->monthClosed($dossier, $statements, $actor);
        if ($gesture['post'] && [] === $this->posting->standing($dossier, PayrollEntries::monthDocument($month))) {
            $check = $this->posting->post($dossier, $statements, $actor);
            if (!$check->isWritable()) {
                throw $this->refused($origin, $where, $check->errors);
            }
        }
    }

    /**
     * « Proposer le maintien » of the « Absences » card, as PayslipsController answers it: the hours of the sick pay
     * rubriques filled from the arrest the card carries, what was typed beside them (the IJSS) kept.
     *
     * @param list<PayrollItemSpec> $plan
     */
    private function proposed(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, string $origin, string $where): PayslipElements
    {
        if (null === $elements->sickLeave) {
            throw $this->refused($origin, $where, ['sickLeave' => 'Le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.']);
        }
        try {
            $proposal = $this->sickPay->propose($employee, $month, $elements->sickLeave);
        } catch (\LogicException $error) {
            throw $this->refused($origin, $where, ['sickLeave' => $error->getMessage()]);
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);
        if ([] !== $filled['missing']) {
            throw $this->refused($origin, $where, ['sickLeave' => 'Le plan de paie n’a pas de rubrique pour une période du maintien.']);
        }

        return $elements->withProposedHours($filled['codes'], $filled['hours']);
    }

    /** @param array<array-key, string> $errors */
    private function refused(string $origin, string $gesture, array $errors): \InvalidArgumentException
    {
        $said = [];
        foreach ($errors as $field => $error) {
            $said[] = $field.' : '.$error;
        }

        return new \InvalidArgumentException($origin.' : '.$gesture.' : '.implode(' ; ', $said));
    }
}
