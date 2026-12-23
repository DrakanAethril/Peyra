<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAnswerKey;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Document\DocumentRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EInvoicingFacts;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\Mission\Preparation\MissionPreludes;
use App\Service\Payroll\Employee\EmployeeFacts;
use App\Service\Payroll\Filing\SocialFilingFacts;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of a mission's answer key (step 2.9b; design-ux.md § 3.3 « Corrigé (saisi dans le PGI
 * en mode corrigé, tolérances) »): « Jouer la mission en mode corrigé » makes the teacher's copy of
 * the template, « Enregistrer comme corrigé » reads it into MissionAnswerKey, the tolerances are set
 * beside. Who may: the mission's author (MissionVoter, in the controller).
 *
 * @phpstan-import-type ExpectedEntry from MissionAnswerKey
 * @phpstan-import-type ExpectedPiece from MissionAnswerKey
 * @phpstan-import-type EntryRow from AnswerKeyReading
 */
final readonly class AnswerKeys
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionAnswerKeyRepository $answerKeys,
        private DossierCopier $copier,
        private EInvoicePlatform $platform,
        private DossierContext $context,
        private DocumentRepository $documents,
        private AuditTrail $auditTrail,
        private SqlQueryRepository $sqlQueries,
        private EInvoicingFacts $einvoicing,
        private EmployeeFacts $employees,
        private SocialFilingFacts $socialFilings,
        private MissionPreludes $preludes,
        private DossierEraser $eraser,
    ) {
    }

    /**
     * The teacher's copy of the mission's template - its content as it is handed out, its date -, of
     * kind AnswerKey: theirs alone, listed nowhere but on the mission. Once per mission. A mission with a prelude has it
     * played there, before the starting state is read; the common library's is nobody's, played by a command.
     *
     * @throws MissionRefused
     */
    public function play(Mission $mission, User|string $teacher, \DateTimeImmutable $now): Dossier
    {
        $template = $mission->getTemplate() ?? throw MissionRefused::of(['answerKey' => 'Le dossier modèle de cette mission a été supprimé : il n’y a plus où jouer la mission.']);
        if (null !== $this->answerKeys->findOneByMission($mission)?->getDossier()) {
            throw MissionRefused::of(['answerKey' => 'Le dossier du corrigé existe déjà : ouvrez-le.']);
        }

        return $this->entityManager->wrapInTransaction(function () use ($mission, $template, $teacher, $now): Dossier {
            $person = $teacher instanceof User ? $teacher : null;
            $copy = new Dossier(DossierKind::AnswerKey, $template->getCompany(), $template->getDossierDate(), $person, null, $now, $person);
            $this->entityManager->persist($copy);
            $this->entityManager->flush();
            $report = $this->copier->copy($template, $copy, CopyKind::Template);
            $this->platform->receiveDue($copy, $now); // its suppliers' Factur-X already arrived (step 6.3f)
            $prelude = MissionPrelude::of($mission);
            if (true === $prelude?->changesTheDossier()) {
                try {
                    $this->preludes->play($copy, $prelude, $teacher, $now); // where the students' dossiers begin too (step 12.4)
                } catch (\Throwable $refused) {
                    $this->eraser->deleteFilesOf((int) $copy->getId()); // the transaction takes back the rows alone
                    throw $refused;
                }
            }
            $baseline = array_map(AnswerKeyReading::fingerprint(...), $this->entryRows($copy));
            $platform = EInvoicingFacts::keys($this->context->within($copy, fn (): array => $this->einvoicing->of($copy)));
            $employees = $this->context->within($copy, fn (): array => $this->employees->of($copy));
            $filings = $this->context->within($copy, fn (): array => $this->socialFilings->of($copy));
            $answerKey = $this->answerKeys->findOneByMission($mission);
            if (null === $answerKey) {
                $this->entityManager->persist(new MissionAnswerKey($mission, $copy, $baseline, $platform, $employees, $filings, $now));
            } else {
                // Its copy was deleted: the record stays, a new copy starts from the template again.
                $answerKey->playIn($copy, $baseline, $platform, $employees, $filings);
            }
            $this->auditTrail->inDossier($copy, AuditAction::DossierCreated, $teacher, \sprintf('Dossier du corrigé de la mission « %s » créé, copie de « %s »', $mission->getTitle(), $template->getLibraryTitle()), [
                'dossier' => $copy->getId(),
                'kind' => DossierKind::AnswerKey->value,
                'source' => $template->getId(),
                'mission' => $mission->getId(),
                'rows' => $report->rowCount(),
            ]);
            $this->auditTrail->record(AuditAction::MissionChanged, $teacher, 'mission', (string) $mission->getId(), \sprintf('Mission « %s » : dossier du corrigé créé', $mission->getTitle()));
            $this->entityManager->flush();

            return $copy;
        });
    }

    /**
     * The recorded answer key of a mission, given to a copy of that mission (step 12.4): the teacher who duplicates a
     * delivered mission corrects with it at once, and plays on in their own copy of its dossier. Nothing when the source
     * has none. The caller holds the transaction.
     */
    public function carry(Mission $source, Mission $copy, User $teacher, \DateTimeImmutable $now): void
    {
        $answerKey = $this->answerKeys->findOneByMission($source);
        $played = $answerKey?->getDossier();
        if (null === $answerKey || null === $played || !$answerKey->isRecorded()) {
            return;
        }
        $dossier = new Dossier(DossierKind::AnswerKey, $played->getCompany(), $played->getDossierDate(), $teacher, null, $now, $teacher);
        $this->entityManager->persist($dossier);
        $this->entityManager->flush();
        $this->copier->copy($played, $dossier, CopyKind::Snapshot);
        $this->entityManager->persist($answerKey->copyFor($copy, $dossier, $teacher, $now));
        $this->auditTrail->inDossier($dossier, AuditAction::DossierCreated, $teacher, \sprintf('Dossier du corrigé de la mission « %s » créé, copie de celui de « %s »', $copy->getTitle(), $source->getTitle()), [
            'dossier' => $dossier->getId(),
            'kind' => DossierKind::AnswerKey->value,
            'source' => $played->getId(),
            'mission' => $copy->getId(),
        ]);
        $this->entityManager->flush();
    }

    /**
     * The copy as it stands now becomes the mission's starting state (step 9A.15): what the demonstration's missions
     * advance the books by before the mission begins - the payroll of the months before the one it is about - is then
     * no part of the answer, as it is no part of what the dossiers held when the mission was given (MissionStart).
     *
     * @throws MissionRefused
     */
    public function rebase(Mission $mission): void
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);
        $copy = $answerKey?->getDossier();
        if (null === $answerKey || null === $copy) {
            throw MissionRefused::of(['answerKey' => 'Jouez d’abord la mission dans le dossier du corrigé.']);
        }
        $baseline = array_map(AnswerKeyReading::fingerprint(...), $this->entryRows($copy));
        $platform = EInvoicingFacts::keys($this->context->within($copy, fn (): array => $this->einvoicing->of($copy)));
        $employees = $this->context->within($copy, fn (): array => $this->employees->of($copy));
        $filings = $this->context->within($copy, fn (): array => $this->socialFilings->of($copy));
        $answerKey->playIn($copy, $baseline, $platform, $employees, $filings);
        $this->entityManager->flush();
    }

    /**
     * « Enregistrer comme corrigé »: the copy as it stands now becomes the answer key - its entries
     * the starting state did not hold, its arrived pièces and what became of them, what it did on the
     * simulated platform since it was made (step 6.3j2), the employees it changed (step 9A.12), what it filed on the
     * social portal and had accepted (step 13.5). Recording again replaces the record; the optional lines of the entries that did not move stay optional.
     *
     * Recorded by the teacher at the screen, it is reviewed by that very gesture; recorded by Peyra from gestures it did
     * not write (`$reviewed` false: a mission created through the connector, step 10.16b), it waits for « J'ai relu le
     * corrigé » before the mission is given.
     *
     * @throws MissionRefused
     */
    public function record(Mission $mission, User|string $teacher, \DateTimeImmutable $now, bool $reviewed = true): MissionAnswerKey
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);
        $copy = $answerKey?->getDossier();
        if (null === $answerKey || null === $copy) {
            throw MissionRefused::of(['answerKey' => 'Jouez d’abord la mission dans le dossier du corrigé.']);
        }
        [$entries, $pieces, $queries, $einvoicing, $employees, $filings] = $this->context->within($copy, function () use ($copy, $answerKey, $mission): array {
            $rows = $this->entryRows($copy);
            $expected = AnswerKeyReading::expected($rows, $answerKey->getBaseline(), $answerKey->getEntries());

            return [$expected, $this->pieces($copy, $expected), $this->queries($mission), EInvoicingFacts::outside($this->einvoicing->of($copy), $answerKey->getEInvoicingBaseline()), null === ($before = $answerKey->getPayrollBaseline()) ? [] : EmployeeFacts::outside($this->employees->of($copy), $before), array_values(array_filter(SocialFilingFacts::outside($this->socialFilings->of($copy), $answerKey->getSocialFilingBaseline()), static fn (array $fact): bool => $fact['accepted']))];
        });
        $answerKey->record($entries, $pieces, $queries, $einvoicing, $employees, $filings, $teacher, $now, $reviewed);
        $this->auditTrail->record(AuditAction::MissionAnswerKeyRecorded, $teacher, 'mission', (string) $mission->getId(), \sprintf('Corrigé de la mission « %s » enregistré%s : %d écriture%s, %d pièce%s', $mission->getTitle(), $reviewed ? '' : ' par Peyra depuis les gestes de Claude, à relire', \count($entries), \count($entries) > 1 ? 's' : '', \count($pieces), \count($pieces) > 1 ? 's' : ''));
        $this->entityManager->flush();

        return $answerKey;
    }

    /**
     * « J'ai relu le corrigé » (conception § 17.13.2, step 10.16b): the mission's author read again the answer key Peyra
     * recorded from Claude's gestures; the mission may then be given. A gesture of the screen alone.
     *
     * @throws MissionRefused
     */
    public function review(Mission $mission, User $teacher, \DateTimeImmutable $now): void
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);
        if (null === $answerKey || !$answerKey->awaitsReview()) {
            throw MissionRefused::of(['answerKey' => 'Ce corrigé n’attend pas de relecture.']);
        }
        $answerKey->review($teacher, $now);
        $this->auditTrail->record(AuditAction::MissionAnswerKeyReviewed, $teacher, 'mission', (string) $mission->getId(), \sprintf('Corrigé de la mission « %s » relu', $mission->getTitle()));
        $this->entityManager->flush();
    }

    /**
     * The queries the teacher joined to the mission's query tasks in the copy (step 5.6), in its
     * context: by task key, the last one joined.
     *
     * @return array<string, string>
     */
    private function queries(Mission $mission): array
    {
        $keys = [];
        foreach ($mission->getTasks() as $task) {
            if (MissionTaskCheck::Query->value === $task['check']) {
                $keys[$task['key']] = true;
            }
        }
        $queries = [];
        foreach ($this->sqlQueries->findAllJoined() as $query) {
            $key = (string) $query->getTaskKey();
            if (isset($keys[$key])) {
                $queries[$key] = $query->getText();
            }
        }

        return $queries;
    }

    /**
     * The tolerances: groups of equivalent accounts, the date window, the optional lines (keys
     * `<entry>.<line>` of the recorded entries).
     *
     * @param list<string> $optional
     *
     * @throws MissionRefused
     */
    public function tolerate(Mission $mission, string $equivalentAccounts, string $dateWindow, array $optional, User $teacher): void
    {
        $answerKey = $this->answerKeys->findOneByMission($mission);
        if (null === $answerKey || !$answerKey->isRecorded()) {
            throw MissionRefused::of(['answerKey' => 'Enregistrez d’abord le corrigé : les tolérances portent sur ses écritures.']);
        }
        [$groups, $groupsFault] = AnswerKeyReading::equivalentAccounts($equivalentAccounts);
        [$days, $daysFault] = AnswerKeyReading::dateWindow($dateWindow);
        $errors = array_filter(['equivalentAccounts' => $groupsFault, 'dateWindow' => $daysFault], static fn (?string $fault): bool => null !== $fault);
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $answerKey->tolerate($groups, $days, AnswerKeyReading::withOptional($answerKey->getEntries(), $optional));
        $this->auditTrail->record(AuditAction::MissionChanged, $teacher, 'mission', (string) $mission->getId(), \sprintf('Mission « %s » modifiée (tolérances du corrigé)', $mission->getTitle()));
        $this->entityManager->flush();
    }

    /** @return list<EntryRow> */
    private function entryRows(Dossier $dossier): array
    {
        return array_values($this->entryRowsById($dossier));
    }

    /**
     * The dossier's entries as AnswerKeyReading reads them, by id, in journal, date and id order
     * (inside its context) - the compared correction (step 2.11a) reads a student's this way.
     *
     * @return array<int, EntryRow>
     */
    public function entryRowsById(Dossier $dossier): array
    {
        return $this->context->within($dossier, function (): array {
            /** @var list<Entry> $entries */
            $entries = $this->entityManager->createQueryBuilder()
                ->select('e', 'l', 'j', 'a', 't')
                ->from(Entry::class, 'e')
                ->join('e.journal', 'j')
                ->leftJoin('e.lines', 'l')
                ->leftJoin('l.account', 'a')
                ->leftJoin('l.thirdParty', 't')
                ->orderBy('j.code', 'ASC')->addOrderBy('e.entryDate', 'ASC')->addOrderBy('e.id', 'ASC')->addOrderBy('l.position', 'ASC')
                ->getQuery()->getResult();
            $rows = [];
            foreach ($entries as $entry) {
                $rows[(int) $entry->getId()] = self::row($entry);
            }

            return $rows;
        });
    }

    /** @return EntryRow */
    private static function row(Entry $entry): array
    {
        $lines = [];
        foreach ($entry->getLines() as $line) {
            $lines[] = [
                'account' => $line->getAccount()->getNumber(),
                'thirdParty' => $line->getThirdParty()?->getCode(),
                'label' => $line->getLabel(),
                'debit' => $line->getDebit()->cents,
                'credit' => $line->getCredit()->cents,
            ];
        }

        return ['journal' => $entry->getJournal()->getCode(), 'date' => $entry->getEntryDate()->format('Y-m-d'), 'document' => $entry->getDocument(), 'label' => $entry->getLabel(), 'state' => $entry->getState()->value, 'lines' => $lines];
    }

    /**
     * The arrived pièces of the copy, in the order they arrived, each with the index of the
     * expected entry it was posted to.
     *
     * @param list<ExpectedEntry> $expected
     *
     * @return list<ExpectedPiece>
     */
    private function pieces(Dossier $copy, array $expected): array
    {
        $byFingerprint = [];
        foreach ($expected as $i => $entry) {
            $byFingerprint[$entry['fingerprint']] ??= $i;
        }
        $pieces = [];
        foreach (array_reverse($this->documents->findByDossier($copy)) as $document) {
            $entry = $document->getEntry();
            $pieces[] = [
                'number' => (string) $document->getNumber(),
                'type' => $document->getType()->value,
                'duplicate' => null !== $document->getDuplicateOf(),
                'thirdParty' => $document->getThirdParty()?->getCode(),
                'state' => $document->getState()->value,
                'entry' => null === $entry ? null : ($byFingerprint[AnswerKeyReading::fingerprint(self::row($entry))] ?? null),
            ];
        }

        return $pieces;
    }
}
