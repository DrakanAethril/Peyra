<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamSession;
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
 * Writes what a candidate's deadline already decided (lot 6, step 6.1b): the dossier is frozen at the
 * deadline whatever runs - every request reads the candidate's time (ExamGate, DossierVoter) -, this only
 * writes it down, once, for each candidate whose time is over and not yet written: the « temps écoulé »
 * line of the exam's journal, dated at the deadline, the mission handed in if it is not, a line of the
 * dossier's trail. Idempotent, under the session's lock. Called by the sheet and the candidate's state
 * as they are read, and by `app:exam:settle` every minute; nothing depends on its passing.
 */
final readonly class ExamSettlements
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExamCandidateRepository $candidates,
        private StudentMissions $missions,
        private ExamJournal $journal,
        private AuditTrail $auditTrail,
        private LockFactory $locks,
        private DossierLive $live,
        private ExamLive $examLive,
    ) {
    }

    /** How many candidates' ends it wrote. */
    public function settle(ExamSession $session, \DateTimeImmutable $now, string $actor = 'Peyra'): int
    {
        $due = array_filter($this->candidates->findBySession($session), static fn ($candidate): bool => $candidate->hasStarted() && null === $candidate->getSettledAt() && ExamLocks::timeOf($candidate, $now)->isFinished());
        if ([] === $due) {
            return 0;
        }
        $lock = $this->locks->createLock(ExamSessions::lockKey($session));
        $lock->acquire(true);
        $settled = [];
        try {
            // Read again under the lock: a suspension or an extension another request wrote moves the deadline.
            $this->entityManager->refresh($session);
            foreach ($due as $candidate) {
                $this->entityManager->refresh($candidate);
                $time = ExamLocks::timeOf($candidate, $now);
                $dossier = $candidate->getDossier();
                if (null !== $candidate->getSettledAt() || !$time->isFinished() || null === $dossier || null === $time->endedAt) {
                    continue;
                }
                $endedAt = (new \DateTimeImmutable('@'.$time->endedAt))->setTimezone($now->getTimezone());
                $name = $candidate->getStudent()->getDisplayName();
                $this->missions->handInFrozen($session->getAssignment(), $dossier, $candidate->getStudent(), $endedAt);
                if ($time->submitted) {
                    $this->journal->record($session, $candidate, ExamEventKind::Submitted, $endedAt, $actor, \sprintf('%s a rendu son travail à %s', $name, FrenchFormat::clock($endedAt)));
                } else {
                    $this->journal->record($session, $candidate, ExamEventKind::TimeUp, $endedAt, $actor, \sprintf('Temps écoulé pour %s à %s : dossier figé', $name, FrenchFormat::clock($endedAt)), ['writtenAt' => $now->format(\DATE_ATOM)]);
                    $this->auditTrail->inDossier($dossier, AuditAction::ExamTimeUp, $actor, \sprintf('Temps écoulé pour l’épreuve « %s » à %s : le dossier est figé', $session->getTitle(), FrenchFormat::clock($endedAt)), ['exam' => $session->getId()]);
                }
                $candidate->settle($now);
                $settled[] = $dossier;
            }
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
        foreach ($settled as $dossier) {
            $this->live->announce($dossier, DossierLive::EXAM);
        }
        if ([] !== $settled) {
            $this->examLive->announce($session);
        }

        return \count($settled);
    }
}
