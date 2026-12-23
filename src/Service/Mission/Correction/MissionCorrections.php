<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssessment;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Audit\AuditAction;
use App\Enum\Exam\ExamKind;
use App\Enum\Mission\GapType;
use App\Enum\Mission\PositioningLevel;
use App\Enum\Shared\BtsProcess;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssessmentRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Exam\ExamLocks;
use App\Service\Mission\Follow\MissionFollowBoard;
use App\Service\Mission\MissionRefused;
use App\Service\Shared\Referential\Referential;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The compared correction of a mission given to a distribution (step 2.11b; maquette 7,
 * design-ux.md § 4.10 points 5 to 8): every copy compared with the answer key (DossierCorrections, and
 * EInvoicingCorrections for the simulated platform, step 6.3j2, PayrollCorrections for the employees, step 9A.12,
 * SocialFilingCorrections for the social portal, step 13.5),
 * the positioning proposed (PositioningProposal) and what the teacher decided - the only thing kept
 * (MissionAssessment) -, the entries side by side for the copy screen (EntryDiff), and the
 * publication, from which each student reads their own gaps (StudentCorrection). Part of the answer
 * key's home: only the teacher's correction screens call it.
 *
 * @phpstan-import-type DiffRow from EntryDiff
 *
 * @phpstan-type EntryPanel array{title: string, expected: ?string, found: ?string, rows: list<DiffRow>, notes: list<string>, missing: bool}
 */
final readonly class MissionCorrections
{
    public const int COMMENT_MAX = 2000;

    public function __construct(
        private MissionFollowBoard $board,
        private DossierCorrections $corrections,
        private MissionAnswerKeyRepository $answerKeys,
        private MissionAssessmentRepository $assessments,
        private Referential $referential,
        private EntityManagerInterface $entityManager,
        private AuditTrail $auditTrail,
        private ExamLocks $exams,
        private EInvoicingCorrections $einvoicing,
        private PayrollCorrections $payroll,
        private SocialFilingCorrections $social,
    ) {
    }

    public function read(MissionAssignment $assignment, \DateTimeImmutable $now): CorrectionBoard
    {
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        $expected = null !== $answerKey && $answerKey->isRecorded() ? $answerKey->getEntries() : [];
        $assessments = $this->assessments->findByAssignment($assignment);
        // The activities the electronic invoicing weighs on (step 6.3j2): those of P1 and P3 the mission aims at.
        $einvoicingActivities = array_values(array_filter($assignment->getMission()->getActivities(), fn (string $code): bool => \in_array($this->referential->activity($code)?->process, [BtsProcess::P1, BtsProcess::P3], true)));
        // The activities the payroll and the social filings compared weigh on (review 9A.R1, step 13.5): those of P4 the mission aims at.
        $payrollActivities = array_values(array_filter($assignment->getMission()->getActivities(), fn (string $code): bool => BtsProcess::P4 === $this->referential->activity($code)?->process));
        $copies = [];
        foreach ($this->board->read($assignment, $now)->rows as $row) {
            $comparison = $this->corrections->compare($assignment, $row->dossier);
            $einvoicing = null === $comparison ? null : $this->einvoicing->compare($assignment, $row->dossier);
            $gaps = null === $comparison ? [] : self::gaps($comparison, array_map(static fn (array $entry): string => $entry['document'], $expected));
            foreach ($einvoicing->gaps ?? [] as $gap) {
                $gaps[] = ['signature' => $gap->signature(), 'text' => GapSentences::einvoicing($gap)];
            }
            $payroll = null === $comparison ? null : $this->payroll->compare($assignment, $row->dossier);
            foreach ($payroll->gaps ?? [] as $gap) {
                $gaps[] = ['signature' => $gap->signature(), 'text' => $gap->sentence()];
            }
            $social = null === $comparison ? null : $this->social->compare($assignment, $row->dossier);
            foreach ($social->gaps ?? [] as $gap) {
                $gaps[] = ['signature' => $gap->signature(), 'text' => $gap->sentence()];
            }
            $proposals = [];
            if (null !== $comparison && null !== $einvoicing) {
                $level = PositioningProposal::withEInvoicing($comparison, $einvoicing);
                foreach ($einvoicingActivities as $code) {
                    $proposals[$code] = $level;
                }
            }
            if (null !== $comparison && (null !== $payroll || null !== $social)) {
                $level = PositioningProposal::withPayroll($comparison, $payroll, $social);
                foreach ($payrollActivities as $code) {
                    $proposals[$code] = $level;
                }
            }
            $copies[] = new CorrectionCopy(
                $row->dossier,
                $row->displayName,
                $comparison,
                null === $comparison ? null : PositioningProposal::of($comparison),
                $assessments[(int) $row->dossier->getId()] ?? null,
                $gaps,
                $einvoicing,
                $proposals,
                $payroll,
                $social,
            );
        }

        return new CorrectionBoard($assignment, null !== $answerKey && $answerKey->isRecorded(), $copies);
    }

    /**
     * The copy's entries side by side: each expected entry with a gap, then each entry in excess.
     *
     * @return list<EntryPanel>
     */
    public function panels(MissionAssignment $assignment, CorrectionCopy $copy): array
    {
        $answerKey = $this->answerKeys->findOneByMission($assignment->getMission());
        $comparison = $copy->comparison;
        if (null === $answerKey || null === $comparison) {
            return [];
        }
        $equivalent = $answerKey->getEquivalentAccounts();
        $submitted = $comparison->submittedEntries;
        $matched = [];
        foreach ($comparison->entries->matches as $match) {
            $matched[$match->entry] = $match->submitted;
        }
        // A Sage copy's entries set aside by its deposit (step 8.7): counted missing, their reason told.
        $setAside = [];
        foreach ($comparison->sageDeposit?->getReport()['setAside'] ?? [] as $aside) {
            $setAside[EntryComparator::piece($aside['piece'])][] = $aside['message'];
        }
        $panels = [];
        foreach ($answerKey->getEntries() as $index => $entry) {
            $gaps = $comparison->entries->gapsOf($index);
            if ([] === $gaps) {
                continue;
            }
            $entry['lines'] = $comparison->comparedLines($entry['lines']);
            $ids = $matched[$index] ?? [];
            $lines = [];
            foreach ($ids as $id) {
                array_push($lines, ...($submitted[$id]['lines'] ?? []));
            }
            $first = [] === $ids ? null : ($submitted[$ids[0]] ?? null);
            $notes = [];
            foreach ($gaps as $gap) {
                if (null === $gap->account && null === $gap->thirdParty) {
                    $notes[] = GapSentences::entry($gap, $entry['document']);
                }
            }
            if ([] === $ids) {
                foreach ($setAside[EntryComparator::piece($entry['document'])] ?? [] as $message) {
                    $notes[] = 'Écartée du dépôt Sage : '.$message;
                }
            }
            $panels[] = [
                'title' => trim($entry['document'].' · '.$entry['label'], ' ·'),
                'expected' => self::header($entry['journal'], $entry['date']),
                'found' => null === $first ? null : self::header($first['journal'], $first['date']),
                'rows' => [] === $ids ? [] : EntryDiff::rows($entry['lines'], $lines, array_values(array_filter($gaps, static fn (Gap $gap): bool => null !== $gap->account)), $equivalent),
                'notes' => $notes,
                'missing' => [] === $ids,
            ];
            if ([] === $ids) {
                $panels[array_key_last($panels)]['rows'] = EntryDiff::rows($entry['lines'], [], [], $equivalent);
            }
        }
        foreach ($comparison->entries->extraEntries() as $gap) {
            $row = $submitted[$gap->submitted[0] ?? 0] ?? null;
            if (null === $row) {
                continue;
            }
            $panels[] = [
                'title' => trim('Écriture en trop · '.$row['document'], ' ·'),
                'expected' => null,
                'found' => self::header($row['journal'], $row['date']),
                'rows' => EntryDiff::rows([], $row['lines'], [], $equivalent),
                'notes' => [],
                'missing' => false,
            ];
        }

        return $panels;
    }

    /**
     * The activities the mission aims at, as the positioning card names them.
     *
     * @return list<array{code: string, title: string}>
     */
    public function activities(MissionAssignment $assignment): array
    {
        return array_map(fn (string $code): array => ['code' => $code, 'title' => ($this->referential->activity($code)->title ?? $code)], $assignment->getMission()->getActivities());
    }

    /**
     * The teacher's decision on a copy: a level per activity of the mission, a comment.
     *
     * @param array<string, string> $levels by activity code, as posted
     */
    public function decide(MissionAssignment $assignment, Dossier $dossier, array $levels, string $comment, User $teacher, \DateTimeImmutable $now): MissionAssessment
    {
        $decided = [];
        $errors = [];
        foreach ($assignment->getMission()->getActivities() as $code) {
            $level = PositioningLevel::tryFrom((int) ($levels[$code] ?? 0));
            if (null === $level) {
                $errors['level_'.$code] = 'Choisissez un niveau pour cette activité.';
                continue;
            }
            $decided[$code] = $level;
        }
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            $errors['comment'] = \sprintf('Le commentaire tient en %d caractères au plus.', self::COMMENT_MAX);
        }
        if ([] !== $errors) {
            throw MissionRefused::of($errors);
        }
        $assessment = $this->assessments->findOneBy(['assignment' => $assignment, 'dossier' => $dossier]);
        if (null === $assessment) {
            $assessment = new MissionAssessment($assignment, $dossier, $teacher, $now);
            $this->entityManager->persist($assessment);
        }
        $assessment->decide($decided, $comment, $teacher, $now);
        $this->auditTrail->record(AuditAction::MissionAssessed, $teacher, 'mission', (string) $assignment->getMission()->getId(), \sprintf('Positionnement décidé sur la mission « %s »', $assignment->getMission()->getTitle()), ['assignment' => $assignment->getId(), 'dossier' => $dossier->getId()]);
        $this->entityManager->flush();

        return $assessment;
    }

    /**
     * Why the correction cannot be published, or null: the mission of an « Épreuve » (a situation of CCF) never
     * shows its gaps to the candidate; only a mock exam's, like any mission's, is published (step 6.1f).
     */
    public function publishRefusal(MissionAssignment $assignment): ?string
    {
        $exam = $this->exams->examOf($assignment);

        return null !== $exam && ExamKind::Mock !== $exam->getKind()
            ? 'Les écarts d’une épreuve ne sont jamais montrés au candidat : seule la correction d’une épreuve blanche se publie.'
            : null;
    }

    public function publish(MissionAssignment $assignment, User $teacher, \DateTimeImmutable $now): void
    {
        if ($assignment->isCorrectionPublished()) {
            return;
        }
        $refusal = $this->publishRefusal($assignment);
        if (null !== $refusal) {
            throw MissionRefused::of(['publish' => $refusal]);
        }
        $assignment->publishCorrection($teacher, $now);
        $this->auditTrail->record(AuditAction::MissionCorrectionPublished, $teacher, 'mission', (string) $assignment->getMission()->getId(), \sprintf('Correction de la mission « %s » publiée à « %s »', $assignment->getMission()->getTitle(), $assignment->getDistribution()->getTitle()), ['assignment' => $assignment->getId()]);
        $this->entityManager->flush();
    }

    /**
     * A copy's gaps in words, with their signatures: the entries', the pièces', the errors to find
     * that were not found.
     *
     * @param list<string> $pieces the pièce of each expected entry
     *
     * @return list<array{signature: string, text: string}>
     */
    public static function gaps(DossierComparison $comparison, array $pieces): array
    {
        $gaps = [];
        foreach ($comparison->entries->gaps as $gap) {
            if (GapType::ExtraEntry === $gap->type) {
                // An entry in excess is told, and grouped, by the student's own pièce.
                $piece = $comparison->submittedEntries[$gap->submitted[0] ?? 0]['document'] ?? '';
                $gaps[] = ['signature' => $gap->signature().'|'.EntryComparator::piece($piece), 'text' => GapSentences::entry($gap, $piece)];
                continue;
            }
            $gaps[] = ['signature' => $gap->signature(), 'text' => GapSentences::entry($gap, null === $gap->entry ? '' : ($pieces[$gap->entry] ?? ''))];
        }
        foreach ($comparison->pieces->findings as $finding) {
            if (!$finding->outcome->isSpotted()) {
                $gaps[] = ['signature' => GapSentences::missedSignature($finding), 'text' => GapSentences::missed($finding)];
            }
        }
        foreach ($comparison->pieces->gaps as $gap) {
            $gaps[] = ['signature' => $gap->signature(), 'text' => GapSentences::piece($gap)];
        }

        return $gaps;
    }

    private static function header(string $journal, string $date): string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $journal.' · '.(false === $day ? $date : $day->format('d/m/Y'));
    }
}
