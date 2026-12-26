<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamExtension;
use App\Entity\Exam\ExamSession;
use App\Entity\Exam\ExamSuspension;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionCopyState;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Exam\ExamSuspensionRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlan;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierLive;
use App\Service\Mission\MissionAssignments;
use App\Service\Shared\FrenchFormat;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The one door of an exam session's gestures (lot 6, step 6.1): prepare it, change its settings and a
 * candidate's extra time until the start, delete it before any start, note what became of its copies,
 * give the start (step 6.1b) - to every ready candidate at once, or to one -, add time to a candidate,
 * suspend and resume the whole session, close it (step 6.1d).
 * Each gesture writes the exam's journal; nothing else persists the Exam entities. Who may:
 * ExamSessionVoter (its author). `$now` is the server's real time, given by the caller.
 *
 * **The preparation makes everything the exam needs before the day**: in one transaction, a Distribution
 * of the mission's template to the candidates - each a fresh copy, even a student who already holds one
 * of that template -, the mission given to it (due at the end of the scheduled day: it serves nothing
 * else), the candidates and their extra time. The copies are then made in the background like any
 * distribution's: a copy that fails is relaunched from the session's sheet, never on the day itself.
 */
final readonly class ExamSessions
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private ExamSessionRepository $sessions,
        private ExamCandidateRepository $candidates,
        private ExamEventRepository $events,
        private DistributionCopyRepository $copies,
        private Distributions $distributions,
        private MissionAssignments $assignments,
        private ExamJournal $journal,
        private AuditTrail $auditTrail,
        private LockFactory $locks,
        private DossierLive $live,
        private ExamSuspensionRepository $suspensions,
        private ExamLive $examLive,
        private ExamSettlements $settlements,
        private DossierCopier $copier,
        private DossierEraser $eraser,
        private ExamLocks $examLocks,
        private MissionPreparationRepository $preparations,
    ) {
    }

    /** The most minutes one extension adds. */
    public const int MAX_EXTENSION = 120;

    /** The lock every gesture on a session's time takes (start, hand-in, settlement). */
    public static function lockKey(ExamSession $session): string
    {
        return 'exam-session-'.$session->getId();
    }

    /**
     * Gives the start, at `$now`: to one candidate (an oral, a latecomer whose copy was made again), or
     * to every candidate whose copy is ready and who has not started (« Démarrer l'épreuve »). A copy not
     * ready is not started and is named; nobody starts while the session is suspended or closed. Under the
     * session's lock, the candidates read again.
     *
     * @return array{started: list<ExamCandidate>, notReady: list<string>}
     *
     * @throws ExamRefused
     */
    public function start(ExamSession $session, ?ExamCandidate $only, User $by, \DateTimeImmutable $now): array
    {
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        try {
            $this->entityManager->refresh($session);
            if ($session->isClosed()) {
                throw new ExamRefused('L’épreuve est close : plus personne n’y commence.');
            }
            if ([] !== $this->suspensions->suspendedAmong([$session])) {
                throw new ExamRefused('L’épreuve est suspendue : reprenez-la avant de donner un départ.');
            }
            $started = [];
            $notReady = [];
            foreach ($this->candidates->findBySession($session) as $candidate) {
                if (null !== $only && $candidate !== $only) {
                    continue;
                }
                $this->entityManager->refresh($candidate);
                if ($candidate->hasStarted() || null !== $candidate->getAbsentAt()) {
                    continue;
                }
                $dossier = $candidate->getDossier();
                if (null === $dossier || DistributionCopyState::Ready !== $candidate->getCopy()->getState() || [] !== $this->preparations->findUnreadyByDossier([(int) $dossier->getId()])) {
                    $notReady[] = $candidate->getStudent()->getDisplayName();
                    continue;
                }
                $candidate->start($now);
                $this->auditTrail->inDossier($dossier, AuditAction::ExamStarted, $by, \sprintf('Départ de l’épreuve « %s » : %s', $session->getTitle(), FrenchFormat::duration(ExamLocks::timeOf($candidate, $now)->grantedMinutes)), ['exam' => $session->getId()]);
                $started[] = $candidate;
            }
            if (null !== $only && [] === $started) {
                throw new ExamRefused([] === $notReady ? \sprintf('%s a déjà commencé.', $only->getStudent()->getDisplayName()) : \sprintf('La copie de %s n’est pas prête : elle ne peut pas commencer.', $only->getStudent()->getDisplayName()));
            }
            if ([] === $started) {
                throw new ExamRefused([] === $notReady ? 'Tous les candidats ont déjà commencé.' : 'Aucune copie n’est prête : personne ne peut commencer.');
            }
            $names = array_map(static fn (ExamCandidate $candidate): string => $candidate->getStudent()->getDisplayName(), $started);
            if (null === $only) {
                $sentence = \sprintf('Épreuve démarrée à %s pour %d candidat%s', FrenchFormat::clock($now), \count($started), \count($started) > 1 ? 's' : '');
                $this->journal->record($session, null, ExamEventKind::Started, $now, $by, [] === $notReady ? $sentence : $sentence.' ; copie pas prête : '.implode(', ', $notReady), [
                    'candidates' => array_map(static fn (ExamCandidate $candidate): ?int => $candidate->getId(), $started),
                    'notReady' => $notReady,
                ]);
            } else {
                $this->journal->record($session, $only, ExamEventKind::CandidateStarted, $now, $by, \sprintf('%s démarré à %s', $names[0], FrenchFormat::clock($now)));
            }
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        $this->announce($session, $started);

        return ['started' => $started, 'notReady' => $notReady];
    }

    /**
     * Adds time to one candidate, with its reason (« Ajouter du temps », « Rendre le temps perdu »): while
     * their time is under way only - a deadline passed is final, a hand-in too. 1 to 120 minutes. Under the
     * session's lock, the candidate read again; the candidate hears it on their dossier's topic.
     *
     * @throws ExamRefused
     */
    public function extend(ExamCandidate $candidate, int $minutes, string $reason, User $by, \DateTimeImmutable $now): void
    {
        $reason = trim($reason);
        if ($minutes < 1 || $minutes > self::MAX_EXTENSION) {
            throw new ExamRefused(\sprintf('Ajoutez de 1 à %d minutes.', self::MAX_EXTENSION));
        }
        if ('' === $reason) {
            throw new ExamRefused('Indiquez le motif de la prolongation : il figure au journal de l’épreuve.');
        }
        $session = $candidate->getSession();
        $name = $candidate->getStudent()->getDisplayName();
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        try {
            $this->entityManager->refresh($session);
            $this->entityManager->refresh($candidate);
            $time = ExamLocks::timeOf($candidate, $now);
            if (!$time->isUnderWay()) {
                $sentence = 'Le temps de %s est écoulé : une échéance passée est définitive.';
                if ($time->isWaiting()) {
                    $sentence = '%s n’a pas commencé : son temps se règle par le temps majoré.';
                } elseif ($time->submitted) {
                    $sentence = '%s a rendu son travail : son dossier est figé.';
                }
                throw new ExamRefused(\sprintf($sentence, $name));
            }
            $extension = new ExamExtension($candidate, $minutes, $reason, $by, $now);
            $this->entityManager->persist($extension);
            $after = ExamLocks::timeOf($candidate, $now);
            $this->journal->record($session, $candidate, ExamEventKind::Extended, $now, $by, \sprintf('%s accordées à %s (fin à %s) : %s', FrenchFormat::duration($minutes), $name, FrenchFormat::clock(self::at((int) $after->deadline, $now)), $reason), [
                'minutes' => $minutes,
                'reason' => $reason,
                'deadline' => $after->deadline,
            ]);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        $this->announce($session, [$candidate]);
    }

    /**
     * Suspends the whole session for a collective incident, with its reason: every candidate's time stops
     * - their deadline moves back by as long as it lasts (ExamClock) - and nothing is written in their
     * dossiers meanwhile (ExamGate). Only while a candidate's time is under way.
     *
     * @throws ExamRefused
     */
    public function suspend(ExamSession $session, string $reason, User $by, \DateTimeImmutable $now): void
    {
        $reason = trim($reason);
        if ('' === $reason) {
            throw new ExamRefused('Indiquez le motif de la suspension : il figure au journal de l’épreuve.');
        }
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        try {
            $this->entityManager->refresh($session);
            if ($session->isClosed() || null !== $session->openSuspension()) {
                throw new ExamRefused($session->isClosed() ? 'L’épreuve est close.' : 'L’épreuve est déjà suspendue.');
            }
            $underWay = array_values(array_filter($this->candidates->findBySession($session), static fn (ExamCandidate $candidate): bool => ExamLocks::timeOf($candidate, $now)->isUnderWay()));
            if ([] === $underWay) {
                throw new ExamRefused('Aucun candidat n’est en cours : il n’y a rien à suspendre.');
            }
            $this->entityManager->persist(new ExamSuspension($session, $now, $reason, $by));
            $this->journal->record($session, null, ExamEventKind::Suspended, $now, $by, \sprintf('Épreuve suspendue à %s pour %d candidat%s : %s', FrenchFormat::clock($now), \count($underWay), \count($underWay) > 1 ? 's' : '', $reason), [
                'reason' => $reason,
                'candidates' => array_map(static fn (ExamCandidate $candidate): ?int => $candidate->getId(), $underWay),
            ]);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        $this->announce($session, $underWay);
    }

    /**
     * Resumes a suspended session: each deadline has moved back by the suspension's length.
     *
     * @throws ExamRefused
     */
    public function resume(ExamSession $session, User $by, \DateTimeImmutable $now): void
    {
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        try {
            $this->entityManager->refresh($session);
            $suspension = $session->openSuspension() ?? throw new ExamRefused('L’épreuve n’est pas suspendue.');
            $suspension->end($now);
            $seconds = $now->getTimestamp() - $suspension->getStartedAt()->getTimestamp();
            $this->journal->record($session, null, ExamEventKind::Resumed, $now, $by, \sprintf('Épreuve reprise à %s après %s de suspension : les échéances reculent d’autant', FrenchFormat::clock($now), ExamTimeText::remaining($seconds)), [
                'suspendedAt' => $suspension->getStartedAt()->getTimestamp(),
                'seconds' => $seconds,
            ]);
            $this->entityManager->flush();
            $candidates = $this->candidates->findBySession($session);
        } finally {
            $lock->release();
        }
        $this->announce($session, array_values(array_filter($candidates, static fn (ExamCandidate $candidate): bool => ExamLocks::timeOf($candidate, $now)->isUnderWay())));
    }

    /**
     * Closes the session once no candidate's time is under way and its first start was given: the ends
     * the deadlines decided are written first, the candidates who never started are written absent, the
     * session closed. Nothing is deleted.
     *
     * @throws ExamRefused
     */
    public function close(ExamSession $session, User $by, \DateTimeImmutable $now): void
    {
        $this->settlements->settle($session, $now);
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        try {
            $this->entityManager->refresh($session);
            if ($session->isClosed()) {
                throw new ExamRefused('L’épreuve est déjà close.');
            }
            $candidates = $this->candidates->findBySession($session);
            $refusal = self::closeRefusal($session, $candidates, $now);
            if (null !== $refusal) {
                throw new ExamRefused($refusal);
            }
            $absent = [];
            foreach ($candidates as $candidate) {
                $this->entityManager->refresh($candidate);
                if ($candidate->hasStarted() || null !== $candidate->getAbsentAt()) {
                    continue;
                }
                $candidate->markAbsent($now);
                $absent[] = $candidate->getStudent()->getDisplayName();
                $this->journal->record($session, $candidate, ExamEventKind::Absent, $now, $by, \sprintf('%s absent : jamais démarré à la clôture', $candidate->getStudent()->getDisplayName()));
            }
            $session->close($now);
            $this->journal->record($session, null, ExamEventKind::Closed, $now, $by, \sprintf('Épreuve close à %s%s', FrenchFormat::clock($now), [] === $absent ? '' : ' ; absent'.(\count($absent) > 1 ? 's' : '').' : '.implode(', ', $absent)), [
                'absent' => \count($absent),
            ]);
            $this->auditTrail->record(AuditAction::ExamClosed, $by, 'exam', (string) $session->getId(), \sprintf('%s « %s » en %s close', $session->getKind()->label(), $session->getTitle(), $session->getSchoolClass()->getLabel()), ['absent' => \count($absent)]);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        $this->examLive->announce($session);
    }

    /** The longest reason one « Lever le gel » takes (the journal keeps it whole). */
    public const int UNFREEZE_REASON_MAX = 200;

    /** The title a working copy goes by in « Mes dossiers ». */
    public static function workingCopyTitle(ExamSession $session): string
    {
        return mb_substr($session->getTitle(), 0, 120 - mb_strlen(' (après l’épreuve)')).' (après l’épreuve)';
    }

    /**
     * « Lever le gel » (step 6.1f): a **working copy** of a frozen exam dossier - the dossier as it stands,
     * pending work included (CopyKind::Snapshot) - made the candidate's own student dossier, titled « … (après
     * l'épreuve) », which plays no mission. The original stays frozen for good and is what the correction reads.
     * Only once the candidate's time is over, with a reason; the journal of the exam and the trail of both
     * dossiers say who, when and why.
     *
     * @throws ExamRefused
     */
    public function unfreeze(ExamCandidate $candidate, string $reason, User $by, \DateTimeImmutable $now): Dossier
    {
        $reason = trim($reason);
        if ('' === $reason) {
            throw new ExamRefused('Indiquez le motif : il figure au journal de l’épreuve et à la piste d’audit des deux dossiers.');
        }
        if (mb_strlen($reason) > self::UNFREEZE_REASON_MAX) {
            throw new ExamRefused(\sprintf('Le motif tient en %d caractères au plus.', self::UNFREEZE_REASON_MAX));
        }
        $session = $candidate->getSession();
        $this->settlements->settle($session, $now);
        $name = $candidate->getStudent()->getDisplayName();
        $lock = $this->locks->createLock(self::lockKey($session));
        $lock->acquire(true);
        $written = [];
        try {
            $this->entityManager->refresh($candidate);
            $original = $candidate->getDossier();
            if (null === $original || !$candidate->hasStarted() || !ExamLocks::timeOf($candidate, $now)->isFinished()) {
                throw new ExamRefused(\sprintf('Le gel du dossier de %s ne se lève qu’une fois son temps terminé.', $name));
            }
            $copy = $this->connection->transactional(function () use ($candidate, $original, $session, $reason, $by, $now, $name, &$written): Dossier {
                $copy = new Dossier(DossierKind::Student, $original->getCompany(), $original->getDossierDate(), $candidate->getStudent(), $original->getSchoolYear(), $now, $by);
                $copy->comesFrom($original->getSourceTemplate(), $by);
                $copy->describeInLibrary(self::workingCopyTitle($session), null, null, []);
                $this->entityManager->persist($copy);
                $this->entityManager->flush();
                $written[] = (int) $copy->getId();
                $report = $this->copier->copy($original, $copy, CopyKind::Snapshot);
                $this->auditTrail->inDossier($copy, AuditAction::ExamUnfrozen, $by, \sprintf('Copie de travail du dossier d’épreuve de %s (« %s ») : %s', $name, $session->getTitle(), $reason), [
                    'original' => $original->getId(),
                    'rows' => $report->rowCount(),
                    'files' => $report->files,
                ]);
                $this->auditTrail->inDossier($original, AuditAction::ExamUnfrozen, $by, \sprintf('Gel levé : copie de travail faite pour %s, le dossier reste figé. Motif : %s', $name, $reason), ['copy' => $copy->getId()]);
                $this->journal->record($session, $candidate, ExamEventKind::Unfrozen, $now, $by, \sprintf('Gel levé pour %s : copie de travail faite à %s. Motif : %s', $name, FrenchFormat::clock($now), $reason), [
                    'reason' => $reason,
                    'dossier' => $copy->getId(),
                ]);
                $this->entityManager->flush();

                return $copy;
            });
        } catch (\Throwable $exception) {
            foreach ($written as $dossierId) {
                $this->eraser->deleteFilesOf($dossierId);
            }
            throw $exception;
        } finally {
            $lock->release();
        }

        return $copy;
    }

    /**
     * Why the session cannot be closed now, or null: before its first start (it is deleted instead), while
     * it is suspended, while a candidate's time is under way.
     *
     * @param list<ExamCandidate> $candidates
     */
    public static function closeRefusal(ExamSession $session, array $candidates, \DateTimeImmutable $now): ?string
    {
        if ($session->isClosed()) {
            return 'L’épreuve est déjà close.';
        }
        if (null !== $session->openSuspension()) {
            return 'L’épreuve est suspendue : reprenez-la avant de la clore.';
        }
        $started = false;
        foreach ($candidates as $candidate) {
            $started = $started || $candidate->hasStarted();
            if (ExamLocks::timeOf($candidate, $now)->isUnderWay()) {
                return 'Un candidat est encore en cours : l’épreuve se clôt quand plus personne ne compose.';
            }
        }

        return $started ? null : 'L’épreuve n’a pas commencé : supprimez-la plutôt.';
    }

    /**
     * Tells the candidates' pages their time moved (their dossier's topic) and the supervision to read
     * itself again (the session's topic).
     *
     * @param list<ExamCandidate> $candidates
     */
    public function announce(ExamSession $session, array $candidates): void
    {
        foreach ($candidates as $candidate) {
            $dossier = $candidate->getDossier();
            if (null !== $dossier) {
                $this->live->announce($dossier, DossierLive::EXAM);
            }
        }
        $this->examLive->announce($session);
    }

    private static function at(int $epoch, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$epoch))->setTimezone($now->getTimezone());
    }

    /**
     * Prepares the session the plan describes. The récapitulatif's key makes it idempotent: the same key
     * sent again, even at the same instant, answers the session it made and makes nothing.
     *
     * @throws ExamRefused
     */
    public function prepare(ExamPlan $plan, User $by, \DateTimeImmutable $now, string $prepareKey): ExamSession
    {
        $lock = $this->locks->createLock('exam-prepare-'.$prepareKey);
        $lock->acquire(true);
        try {
            return $this->sessions->findOneByPrepareKey($prepareKey) ?? $this->create($plan, $by, $now, $prepareKey);
        } finally {
            $lock->release();
        }
    }

    /** @throws ExamRefused */
    private function create(ExamPlan $plan, User $by, \DateTimeImmutable $now, string $prepareKey): ExamSession
    {
        $mission = $plan->mission;
        $settings = $plan->settings;
        $template = $mission?->getTemplate();
        if (!$plan->isValid() || null === $mission || null === $settings || null === $template) {
            throw new ExamRefused(array_values($plan->faults)[0] ?? 'L’épreuve ne peut pas être préparée ainsi.');
        }
        $lines = $plan->ticked();
        $students = array_map(static fn (ExamCandidateLine $line): User => $line->student, $lines);
        $ids = array_map(static fn (User $student): int => $student->getId() ?? 0, $students);
        // Nobody counts as already holding the template: each candidate gets a fresh copy.
        $distributionPlan = DistributionPlan::of($template, $plan->schoolClass, $students, [], new DistributionChoices($ids, DistributionMode::Individual, [], [], ''));

        $this->connection->beginTransaction();
        try {
            $distribution = $this->distributions->launch($distributionPlan, $by, $now);
            $assignment = $this->assignments->give($mission, $distribution, $settings->dueAt(), $by, $now);
            $session = new ExamSession($plan->schoolClass, $by, $mission, $settings, $distribution, $assignment, $prepareKey, $now);
            $this->entityManager->persist($session);
            $copies = [];
            foreach ($this->copies->findByDistribution($distribution) as $copy) {
                $copies[$copy->getStudent()?->getId() ?? 0] = $copy;
            }
            foreach ($lines as $line) {
                $copy = $copies[$line->student->getId() ?? 0] ?? throw new \LogicException('Each candidate has a copy.');
                $this->entityManager->persist(new ExamCandidate($session, $line->student, $copy, $line->extraTime ?? 0));
            }
            $this->entityManager->flush();
            $this->journal->record($session, null, ExamEventKind::Prepared, $now, $by, \sprintf('%s « %s » préparée en %s : %s', $settings->kind->label(), $settings->title, $plan->schoolClass->getLabel(), mb_lcfirst($plan->sentence())), [
                'mission' => $mission->getId(),
                'distribution' => $distribution->getId(),
                'candidates' => \count($lines),
                'extraTime' => $plan->withExtraTime(),
            ]);
            $this->auditTrail->record(AuditAction::ExamPrepared, $by, 'exam', (string) $session->getId(), \sprintf('%s « %s » préparée en %s sur la mission « %s »', $settings->kind->label(), $settings->title, $plan->schoolClass->getLabel(), $mission->getTitle()), [
                'distribution' => $distribution->getId(),
                'candidates' => \count($lines),
            ]);
            $this->entityManager->flush();
            $this->connection->commit();
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }

        return $session;
    }

    /**
     * Changes the settings until the first start.
     *
     * @throws ExamRefused
     */
    public function update(ExamSession $session, ExamSettings $settings, User $by, \DateTimeImmutable $now): bool
    {
        $this->refuseOnceStarted($session, 'L’épreuve a commencé : ses réglages ne changent plus.');
        $before = $session->settings();
        if ($before == $settings) {
            return false;
        }
        $session->apply($settings);
        $this->journal->record($session, null, ExamEventKind::Updated, $now, $by, \sprintf('Réglages de « %s » modifiés : %s, %s, %s', $settings->title, FrenchFormat::duration($settings->durationMinutes), mb_lcfirst($settings->level->label()), mb_lcfirst($settings->behaviour->label())), [
            'kind' => $settings->kind->value,
            'duration' => $settings->durationMinutes,
            'scheduledAt' => $settings->scheduledAt->format('Y-m-d H:i'),
            'level' => $settings->level->value,
            'behaviour' => $settings->behaviour->value,
            'productions' => array_map(static fn ($production): string => $production->value, $settings->productions),
        ]);
        $this->entityManager->flush();

        return true;
    }

    /**
     * A candidate's extra time, in percent, until their start.
     *
     * @throws ExamRefused
     */
    public function setExtraTime(ExamCandidate $candidate, int $percent, User $by, \DateTimeImmutable $now): bool
    {
        if ($candidate->hasStarted()) {
            throw new ExamRefused(\sprintf('%s a commencé : son temps majoré ne change plus.', $candidate->getStudent()->getDisplayName()));
        }
        if ($percent < 0 || $percent > ExamCandidate::MAX_EXTRA_TIME) {
            throw new ExamRefused(\sprintf('Le temps majoré est un pourcentage entier de 0 à %d (33 pour un tiers-temps).', ExamCandidate::MAX_EXTRA_TIME));
        }
        $before = $candidate->getExtraTimePercent();
        if ($before === $percent) {
            return false;
        }
        $candidate->setExtraTimePercent($percent);
        $this->journal->record($candidate->getSession(), $candidate, ExamEventKind::ExtraTimeChanged, $now, $by, \sprintf('Temps majoré de %s : %s → %s', $candidate->getStudent()->getDisplayName(), self::percent($before), self::percent($percent)), [
            'before' => $before,
            'after' => $percent,
        ]);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Deletes the session before any start (its author's gesture, the title typed): its distribution is
     * withdrawn - its dossiers deleted -, its journal goes with it, the audit trail keeps a line. Answers
     * the sentence that refuses, or null once done. Inside the release reset (step 9A.P) a session that started
     * goes too (`ExamLocks::liftedForReleaseReset()`); the actor is then the command's name.
     */
    public function delete(ExamSession $session, string $typed, User|string $by): ?string
    {
        if (!$this->examLocks->isLifted() && $this->hasStarted($session)) {
            return 'L’épreuve a commencé : elle ne se supprime plus, ni ses dossiers, ni son journal.';
        }
        if (trim($typed) !== $session->getTitle()) {
            return \sprintf('Tapez « %s » pour supprimer cette épreuve.', $session->getTitle());
        }
        $distribution = $session->getDistribution();
        $id = (string) $session->getId();
        $summary = \sprintf('%s « %s » en %s supprimée avant tout départ', $session->getKind()->label(), $session->getTitle(), $session->getSchoolClass()->getLabel());
        // The session, its candidates, its journal and the mission given go with the distribution (ON DELETE
        // CASCADE): the unit of work must not hold them any more.
        foreach ($this->events->findBySession($session) as $event) {
            $this->entityManager->detach($event);
        }
        foreach ($this->candidates->findBySession($session) as $candidate) {
            // A session that started (the release reset alone deletes one) holds extensions and suspensions too.
            foreach ($candidate->getExtensions() as $extension) {
                $this->entityManager->detach($extension);
            }
            $this->entityManager->detach($candidate);
        }
        foreach ($this->suspensions->findBy(['session' => $session]) as $suspension) {
            $this->entityManager->detach($suspension);
        }
        $this->entityManager->detach($session->getAssignment());
        $this->entityManager->detach($session);
        $refusal = $this->distributions->withdraw($distribution, $distribution->getTitle(), $by);
        if (null !== $refusal) {
            return $refusal;
        }
        // A withdrawal made again after the database gave it up has forgotten who was read before it.
        $by = $by instanceof User ? $this->entityManager->find(User::class, $by->getId()) ?? throw new \LogicException('The person deleting.') : $by;
        $this->auditTrail->record(AuditAction::ExamDeleted, $by, 'exam', $id, $summary, ['distribution' => $distribution->getId()]);
        $this->entityManager->flush();

        return null;
    }

    /**
     * Notes in the journal what became of a candidate's copy (made, or stopped) - called once a copy of a
     * distribution is finished; a copy that belongs to no exam is left alone.
     */
    public function recordCopy(DistributionCopy $copy, \DateTimeImmutable $now): void
    {
        $candidate = $this->candidates->findOneByCopy($copy);
        if (null === $candidate) {
            return;
        }
        $name = $candidate->getStudent()->getDisplayName();
        match ($copy->getState()) {
            DistributionCopyState::Ready => $this->journal->record($candidate->getSession(), $candidate, ExamEventKind::CopyReady, $now, 'Peyra', \sprintf('Copie de %s prête', $name), ['dossier' => $copy->getDossier()?->getId()]),
            DistributionCopyState::Failed => $this->journal->record($candidate->getSession(), $candidate, ExamEventKind::CopyFailed, $now, 'Peyra', \sprintf('Copie de %s en échec : %s', $name, (string) $copy->getFailure())),
            default => null,
        };
        $this->entityManager->flush();
        $this->examLive->announce($candidate->getSession());
    }

    /** Whether a candidate of the session has started: from then on its settings and its existence are fixed. */
    public function hasStarted(ExamSession $session): bool
    {
        foreach ($this->candidates->findBySession($session) as $candidate) {
            if ($candidate->hasStarted()) {
                return true;
            }
        }

        return false;
    }

    private function refuseOnceStarted(ExamSession $session, string $sentence): void
    {
        if ($this->hasStarted($session)) {
            throw new ExamRefused($sentence);
        }
    }

    /** « + 33 % », « aucun ». */
    private static function percent(int $percent): string
    {
        return 0 === $percent ? 'aucun' : '+ '.$percent.' %';
    }
}
