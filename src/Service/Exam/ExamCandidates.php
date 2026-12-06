<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Exam\ExamCandidateRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\DossierLive;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The one door of a candidate's own gestures (lot 6, step 6.1b): « Rendre mon travail », and the presence
 * their page notes as it asks for its state (step 6.1d). Under the
 * session's lock, the candidate read again - two tabs make one hand-in, the second is told so -, while
 * their time runs: the hand-in is dated, the mission handed in without a restore point (the freeze keeps
 * the dossier), a line of the dossier's trail and of the exam's journal. The grid's pending work and the
 * drafts stay as they are: nothing is saved nor validated in the candidate's place. `$now` is the
 * server's real time, given by the caller.
 */
final readonly class ExamCandidates
{
    /** A page asks every 30 seconds: its presence is written at most this often. */
    public const int PRESENCE_WRITE_SECONDS = 25;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private StudentMissions $missions,
        private ExamJournal $journal,
        private AuditTrail $auditTrail,
        private LockFactory $locks,
        private DossierLive $live,
        private ExamCandidateRepository $candidates,
        private ExamLive $examLive,
    ) {
    }

    /**
     * Notes that the candidate's page asked for its state at `$now` - at most one write every
     * PRESENCE_WRITE_SECONDS -, and writes in the journal their first sighting, or their resumption after
     * a silence while their time ran (ExamPresence): « revu après 6 min d'absence (de 14 h 05 à 14 h 11) »,
     * which the supervision offers to give back. A cut does not stop the time.
     */
    public function notePresence(ExamCandidate $candidate, \DateTimeImmutable $now): void
    {
        $lastSeen = $candidate->getLastSeenAt();
        $since = $now->modify('-'.self::PRESENCE_WRITE_SECONDS.' seconds');
        if ((null !== $lastSeen && $lastSeen >= $since) || !$this->candidates->noteSeen($candidate, $now, $since)) {
            return;
        }
        $session = $candidate->getSession();
        $name = $candidate->getStudent()->getDisplayName();
        $time = ExamLocks::timeOf($candidate, $now);
        if (null === $candidate->getFirstSeenAt()) {
            $this->journal->record($session, $candidate, ExamEventKind::FirstSeen, $now, $candidate->getStudent(), \sprintf('%s vu pour la première fois à %s%s', $name, FrenchFormat::clock($now), $time->isWaiting() ? ', sur la page d’attente' : ''));
        } else {
            $resumption = ExamPresence::resumption($lastSeen?->getTimestamp(), $candidate->getStartedAt()?->getTimestamp(), $time->isUnderWay(), $session->suspensionSpans(), $now->getTimestamp());
            if (null === $resumption) {
                return;
            }
            $from = (new \DateTimeImmutable('@'.$resumption->from))->setTimezone($now->getTimezone());
            $this->journal->record($session, $candidate, ExamEventKind::SeenAgain, $now, $candidate->getStudent(), \sprintf('%s revu après %s d’absence (de %s à %s)', $name, FrenchFormat::duration($resumption->minutes), FrenchFormat::clock($from), FrenchFormat::clock($now)), [
                'from' => $resumption->from,
                'to' => $resumption->to,
                'lostSeconds' => $resumption->lostSeconds,
                'minutes' => $resumption->minutes,
            ]);
        }
        $this->entityManager->flush();
        $this->examLive->announce($session);
    }

    /** @throws ExamRefused */
    public function submit(ExamCandidate $candidate, User $by, \DateTimeImmutable $now): void
    {
        $session = $candidate->getSession();
        $dossier = $candidate->getDossier() ?? throw new ExamRefused('Votre copie n’est pas encore prête.');
        $lock = $this->locks->createLock(ExamSessions::lockKey($session));
        $lock->acquire(true);
        try {
            // Read again under the lock: the session too, for a suspension another request opened.
            $this->entityManager->refresh($session);
            $this->entityManager->refresh($candidate);
            $time = ExamLocks::timeOf($candidate, $now);
            if (!$time->isRunning()) {
                throw new ExamRefused(match (true) {
                    $time->submitted => 'Votre travail est déjà rendu : le dossier est figé.', $time->isFinished() => 'Le temps est écoulé : le dossier est figé.', $time->isSuspended() => 'L’épreuve est suspendue : vous rendrez votre travail à la reprise.', default => 'L’épreuve n’a pas commencé.',
                });
            }
            $candidate->submit($now);
            $this->missions->handInFrozen($session->getAssignment(), $dossier, $by, $now);
            $this->auditTrail->inDossier($dossier, AuditAction::ExamSubmitted, $by, \sprintf('Travail rendu pour l’épreuve « %s » : le dossier est figé', $session->getTitle()), ['exam' => $session->getId()]);
            $this->journal->record($session, $candidate, ExamEventKind::Submitted, $now, $by, \sprintf('%s a rendu son travail à %s', $candidate->getStudent()->getDisplayName(), FrenchFormat::clock($now)), [
                'deadline' => $time->deadline,
            ]);
            $candidate->settle($now);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        $this->live->announce($dossier, DossierLive::EXAM);
        $this->examLive->announce($session);
    }
}
