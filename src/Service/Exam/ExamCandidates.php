<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Exam\ExamEventKind;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\DossierLive;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The one door of a candidate's own gestures (lot 6, step 6.1b): « Rendre mon travail ». Under the
 * session's lock, the candidate read again - two tabs make one hand-in, the second is told so -, while
 * their time runs: the hand-in is dated, the mission handed in without a restore point (the freeze keeps
 * the dossier), a line of the dossier's trail and of the exam's journal. The grid's pending work and the
 * drafts stay as they are: nothing is saved nor validated in the candidate's place. `$now` is the
 * server's real time, given by the caller.
 */
final readonly class ExamCandidates
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private StudentMissions $missions,
        private ExamJournal $journal,
        private AuditTrail $auditTrail,
        private LockFactory $locks,
        private DossierLive $live,
    ) {
    }

    /** @throws ExamRefused */
    public function submit(ExamCandidate $candidate, User $by, \DateTimeImmutable $now): void
    {
        $session = $candidate->getSession();
        $dossier = $candidate->getDossier() ?? throw new ExamRefused('Votre copie n’est pas encore prête.');
        $lock = $this->locks->createLock(ExamSessions::lockKey($session));
        $lock->acquire(true);
        try {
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
    }
}
