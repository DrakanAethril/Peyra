<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Document\DocumentRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Document\PieceAnomaly;
use App\Service\Document\Preparation\AnswerKey;
use App\Service\Document\Preparation\PieceReading;
use App\Service\Document\Preparation\SlippedErrors;
use App\Service\Document\Processing\PieceParty;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeyReading;

/**
 * A student's dossier compared with its mission's answer key (step 2.11a, conception § 6): the
 * dossier is read at its « Rendu » point (MissionProgress::$restorePoint, once ready), else as it
 * stands now; its entries are those it did not hold when the mission was given (MissionStart, step
 * 2.11b; else the answer key's starting state - the same fingerprints as AnswerKeyReading::expected(),
 * one fingerprint answering for one entry), and the pièces it had processed by then are left out;
 * handed to EntryComparator with the tolerances; its arrived pièces, what the teacher hid in each
 * (Document::$answerKey, the generator's faults, the doublon) and the entries written on them, to
 * PieceComparator. Reads only: nothing is written. Part of the answer key's home
 * (AnswerKeyStaysHomeTest): no student screen calls it.
 *
 * **A mission played on Sage** (step 8.7, conception § 15) is read in the dossier of the copy's latest
 * deposit made - its « Rendu » -, whose entries are the copy's then the export's (the same
 * fingerprints for what the copy held: the deposit copies it); a copy with none is « non déposée »:
 * nothing is compared (null, as without an answer key). Only the entries are compared - the pièces
 * are processed in Peyra, not on Sage - and a third party counts on a collective account only, on
 * both sides (DossierComparison::thirdPartiesOn()).
 *
 * @phpstan-import-type EntryRow from AnswerKeyReading
 * @phpstan-import-type ComparedEntry from EntryComparator
 * @phpstan-import-type CheckedPiece from PieceComparator
 * @phpstan-import-type CheckedError from PieceComparator
 */
final readonly class DossierCorrections
{
    public function __construct(
        private MissionAnswerKeyRepository $answerKeys,
        private MissionProgressRepository $progress,
        private EntryRows $rows,
        private DocumentRepository $documents,
        private ThirdPartyRepository $thirdParties,
        private DossierContext $context,
        private MissionStarts $starts,
        private SageDepositRepository $sageDeposits,
    ) {
    }

    /** Null while the mission has no recorded answer key: there is nothing to compare with. */
    public function compare(MissionAssignment $assignment, Dossier $dossier): ?DossierComparison
    {
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        if (null === $answerKey || !$answerKey->isRecorded()) {
            return null;
        }
        $start = $this->starts->of($assignment, $dossier);
        $baseline = $start?->getEntries() ?? $answerKey->getBaseline();
        if ($assignment->getMission()->isOnSage()) {
            return $this->compareDeposit($assignment, $dossier, $answerKey, $baseline);
        }
        $point = $this->progress->findOneFor($assignment, $dossier)?->getRestorePoint();
        $source = null !== $point && $point->isReady() ? $point->getSnapshot() : $dossier;

        // What the student added since the mission was given (its « départ de mission »), against what
        // the teacher added to the answer key's copy since its start; a dossier given no start (copied
        // after the mission was given) started from the template, as the answer key did.
        return $this->compareSource($answerKey, $source, $baseline, $start?->getHandledPieces() ?? [], $source !== $dossier);
    }

    /**
     * The answer key's own dossier compared with its answer key, as a student's that played it would be: from the
     * answer key's starting state. What the automatic check of a construction reads (step 10.10): no gap is expected.
     * Null while the mission has no recorded answer key or no copy of it.
     */
    public function compareAnswerKey(Mission $mission): ?DossierComparison
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);
        $copy = $answerKey?->getDossier();
        if (null === $answerKey || null === $copy || !$answerKey->isRecorded() || $mission->isOnSage()) {
            return null;
        }

        return $this->compareSource($answerKey, $copy, $answerKey->getBaseline(), [], false);
    }

    /**
     * @param list<string> $baseline
     * @param list<string> $handledPieces
     */
    private function compareSource(MissionAnswerKey $answerKey, Dossier $source, array $baseline, array $handledPieces, bool $submittedPoint): DossierComparison
    {
        $submitted = self::outsideBaseline($this->rows->byId($source), $baseline);
        $handled = array_fill_keys($handledPieces, true);
        $pieces = array_values(array_filter(
            $this->context->within($source, fn (): array => $this->pieces($source, $submitted)),
            static fn (array $piece): bool => !isset($handled[PieceComparator::arrivalKey($piece['number'], $piece['duplicate'])]),
        ));

        return new DossierComparison(
            EntryComparator::compare(self::expected($answerKey), $submitted, $answerKey->getEquivalentAccounts(), $answerKey->getDateWindowDays()),
            PieceComparator::compare(array_map(static fn (array $piece): array => ['number' => $piece['number'], 'duplicate' => $piece['duplicate'], 'state' => $piece['state']], $answerKey->getPieces()), $pieces, array_column(self::expected($answerKey), 'document')),
            $submittedPoint,
            $submitted,
        );
    }

    /**
     * A copy of a mission played on Sage, read in its latest deposit made; null when none is made.
     *
     * @param list<string> $baseline
     */
    private function compareDeposit(MissionAssignment $assignment, Dossier $copy, MissionAnswerKey $answerKey, array $baseline): ?DossierComparison
    {
        $deposit = $this->sageDeposits->findLatestMadeFor($copy, $assignment);
        $source = $deposit?->getDossier();
        if (null === $deposit || null === $source) {
            return null;
        }
        $collective = $this->rows->collectiveAccounts($source);
        $submitted = [];
        foreach (self::outsideBaseline($this->rows->byId($source), $baseline) as $id => $row) {
            $row['lines'] = DossierComparison::thirdPartiesOn($row['lines'], $collective);
            $submitted[$id] = $row;
        }
        $expected = array_map(static fn (array $entry): array => ['lines' => DossierComparison::thirdPartiesOn($entry['lines'], $collective)] + $entry, self::expected($answerKey));

        return new DossierComparison(
            EntryComparator::compare($expected, $submitted, $answerKey->getEquivalentAccounts(), $answerKey->getDateWindowDays()),
            PieceComparator::compare([], []),
            true,
            $submitted,
            $deposit,
            $collective,
        );
    }

    /**
     * The entries a fingerprint of the baseline does not answer for.
     *
     * @param array<int, EntryRow> $rows
     * @param list<string>         $baseline
     *
     * @return array<int, EntryRow>
     */
    public static function outsideBaseline(array $rows, array $baseline): array
    {
        $left = [];
        foreach ($baseline as $fingerprint) {
            $left[$fingerprint] = ($left[$fingerprint] ?? 0) + 1;
        }
        $kept = [];
        foreach ($rows as $id => $row) {
            $fingerprint = AnswerKeyReading::fingerprint($row);
            if (($left[$fingerprint] ?? 0) > 0) {
                --$left[$fingerprint];
                continue;
            }
            $kept[$id] = $row;
        }

        return $kept;
    }

    /** @return list<ComparedEntry> */
    private static function expected(MissionAnswerKey $answerKey): array
    {
        return array_map(static fn (array $entry): array => ['journal' => $entry['journal'], 'date' => $entry['date'], 'document' => $entry['document'], 'lines' => $entry['lines']], $answerKey->getEntries());
    }

    /**
     * @param array<int, EntryRow> $submitted
     *
     * @return list<CheckedPiece>
     */
    private function pieces(Dossier $source, array $submitted): array
    {
        $posted = [];
        foreach ($submitted as $row) {
            $piece = EntryComparator::piece($row['document']);
            foreach ($row['lines'] as $line) {
                $key = $line['account'].'|'.($line['thirdParty'] ?? '');
                $posted[$piece][$key] = ($posted[$piece][$key] ?? 0) + $line['debit'] - $line['credit'];
            }
        }
        $parties = [];
        $auxiliary = [];
        foreach ($this->thirdParties->findByDossier($source) as $party) {
            $parties[$party->getCode()] = $party;
            $account = $party->getAccount();
            if (null !== $party->getAuxiliaryCode() && null !== $account) {
                $auxiliary[$party->getAuxiliaryCode()] = [$account->getNumber(), $party->getCode()];
            }
        }
        $partyOf = static fn (string $code): ?PieceParty => isset($parties[$code]) ? PieceParty::of($parties[$code]) : null;

        $pieces = [];
        foreach (array_reverse($this->documents->findByDossier($source)) as $document) {
            $number = (string) $document->getNumber();
            $pieces[] = [
                'id' => (int) $document->getId(),
                'number' => $number,
                'duplicate' => null !== $document->getDuplicateOf(),
                'state' => $document->getState()->value,
                'anomalies' => array_map(static fn (PieceAnomaly $anomaly): array => ['nature' => $anomaly->nature->value, 'outcome' => $anomaly->outcome->value], $document->getAnomalies()),
                'faults' => self::faults($document),
                'errors' => self::errors($document, $partyOf, $auxiliary),
                'posted' => $posted[EntryComparator::piece($number)] ?? null,
            ];
        }

        return $pieces;
    }

    /**
     * The generator's faults on it (a missing mention, the supplier's miscalculations), its doublon
     * apart: the second arrival is its own finding.
     *
     * @return list<string>
     */
    private static function faults(Document $document): array
    {
        $generation = $document->getGeneration() ?? [];
        $faults = \is_string($generation['missingMention'] ?? null) ? ['missing_mention'] : [];
        foreach (\is_array($generation['faults'] ?? null) ? $generation['faults'] : [] as $fault) {
            if (\is_string($fault) && 'duplicate' !== $fault) {
                $faults[] = $fault;
            }
        }

        return $faults;
    }

    /**
     * The errors slipped into it, each with the value its field holds now and the nets that error
     * alone made wrong in the entry proposed.
     *
     * @param callable(string): ?PieceParty           $partyOf
     * @param array<string, array{0: string, 1: string}> $auxiliary an auxiliary code's account and third party
     *
     * @return list<CheckedError>
     */
    private static function errors(Document $document, callable $partyOf, array $auxiliary): array
    {
        $stored = $document->getAnswerKey();
        if (null === $stored) {
            return [];
        }
        $key = AnswerKey::fromArray($stored);
        $now = PieceReading::of($document);
        $right = null === $key->proposal ? [] : self::nets($key->proposal->lines, $auxiliary);
        $errors = [];
        foreach ($key->errors as $error) {
            $wrongNets = [];
            if ($error->place->touchesProposal() && null !== $key->proposal) {
                $received = SlippedErrors::apply(new AnswerKey($key->reading, $key->proposal, [$error]), $partyOf)[1];
                foreach (self::nets($received->lines ?? [], $auxiliary) as $netKey => $net) {
                    if (0 !== $net && $net !== ($right[$netKey] ?? 0)) {
                        $wrongNets[$netKey] = $net;
                    }
                }
            }
            $errors[] = [
                'target' => $error->target,
                'nature' => $error->nature->value,
                'place' => $error->place->value,
                'wrong' => $error->wrong,
                'reading' => SlippedErrors::isReadingTarget($error->target) ? $now->value($error->target) : null,
                'wrongNets' => $wrongNets,
            ];
        }

        return $errors;
    }

    /**
     * Grid lines as an entry's lines read them: nets per « account|third party », an auxiliary
     * code standing for its collective account and its third party.
     *
     * @param list<GridLine>                             $lines
     * @param array<string, array{0: string, 1: string}> $auxiliary
     *
     * @return array<string, int>
     */
    private static function nets(array $lines, array $auxiliary): array
    {
        $nets = [];
        foreach ($lines as $line) {
            [$account, $party] = $auxiliary[$line->account] ?? [$line->account, $line->thirdParty];
            $key = $account.'|'.$party;
            $nets[$key] = ($nets[$key] ?? 0) + $line->debit - $line->credit;
        }

        return $nets;
    }
}
