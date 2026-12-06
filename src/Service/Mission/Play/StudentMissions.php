<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionProgress;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreQueue;
use App\Service\Dossier\Restore\RestoreRefused;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Follow\MissionActivity;
use App\Service\Mission\MissionRefused;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The student's gestures on the mission their dossier plays (step 2.9b; design-ux.md § 2.3): « Tâche
 * terminée » and its undoing on a task the student ticks, while the mission is not handed in; and
 * « Rendre la mission », once: a « Rendu » restore point freezes the dossier as it is - what the
 * teacher corrects -, outside the limit of ten. Who may: a student who works in the dossier
 * (DossierVoter::EDIT, in the controller). Each gesture is a line of the dossier's trail.
 */
final readonly class StudentMissions
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CurrentMission $current,
        private MissionProgressRepository $progresses,
        private RestorePoints $restorePoints,
        private RestoreQueue $queue,
        private AuditTrail $auditTrail,
    ) {
    }

    /** @throws MissionRefused */
    public function declare(Dossier $dossier, string $key, bool $done, User $student): void
    {
        $assignment = $this->assignment($dossier);
        $task = null;
        foreach ($assignment->getMission()->getTasks() as $one) {
            if ($one['key'] === $key) {
                $task = $one;
            }
        }
        if (null === $task || MissionTaskCheck::Declared->value !== $task['check']) {
            throw MissionRefused::of(['task' => 'Cette tâche se coche d’elle-même, quand le travail est fait dans le dossier.']);
        }
        $this->transactional(function () use ($assignment, $dossier, $key, $done, $task, $student): void {
            $progress = $this->lockedProgress($assignment, $dossier);
            if ($progress->isSubmitted()) {
                throw MissionRefused::of(['task' => 'La mission est rendue : ses tâches ne se cochent plus.']);
            }
            if ($progress->hasDeclared($key) === $done) {
                return;
            }
            $progress->declare($key, $done);
            $this->auditTrail->inDossier($dossier, AuditAction::MissionTaskDeclared, $student, \sprintf('Tâche « %s » %s', $task['title'], $done ? 'terminée' : 'rouverte'), ['mission' => $assignment->getMission()->getId(), 'task' => $key, 'done' => $done]);
            $this->entityManager->flush();
        });
    }

    /**
     * The hand-in, once: under a lock on the dossier's progress row, read again (review 2.12a) - two
     * members of a group who hand in at the same second make one « Rendu » point, the second is told
     * the mission is handed in.
     *
     * @throws MissionRefused
     */
    public function submit(Dossier $dossier, User $student, \DateTimeImmutable $now): RestorePoint
    {
        $assignment = $this->assignment($dossier);
        if ($assignment->getMission()->isOnSage()) {
            throw MissionRefused::of(['submit' => 'Cette mission se rend en déposant l’export de Sage.']);
        }
        $point = $this->transactional(function () use ($assignment, $dossier, $student, $now): RestorePoint {
            $progress = $this->lockedProgress($assignment, $dossier);
            if ($progress->isSubmitted()) {
                throw MissionRefused::of(['submit' => 'La mission est déjà rendue.']);
            }
            try {
                $this->restorePoints->expectFree($dossier);
            } catch (RestoreRefused $refused) {
                throw MissionRefused::of(['submit' => $refused->getMessage()]);
            }
            $name = mb_substr('Rendu · '.$assignment->getMission()->getTitle(), 0, RestorePoint::NAME_MAX);
            $point = $this->restorePoints->create($dossier, $name, RestorePointOrigin::Submitted, $student, $now);
            $progress->markSubmitted($student, $point, $now);
            $this->auditTrail->inDossier($dossier, AuditAction::MissionSubmitted, $student, \sprintf('Mission « %s » rendue', $assignment->getMission()->getTitle()), ['mission' => $assignment->getMission()->getId(), 'late' => $assignment->getDueAt() < $now]);
            $this->entityManager->flush();

            return $point;
        });
        $this->queue->point($point);

        return $point;
    }

    /**
     * The mission of an exam dossier handed in by the exam's end (lot 6, step 6.1b: « Rendre mon
     * travail », or the time run out): no « Rendu » point - the exam's freeze keeps the dossier as it is,
     * and the correction reads it so. Nothing is done when it is handed in already. Flushed here.
     */
    public function handInFrozen(MissionAssignment $assignment, Dossier $dossier, User $by, \DateTimeImmutable $at): bool
    {
        return $this->transactional(function () use ($assignment, $dossier, $by, $at): bool {
            $progress = $this->lockedProgress($assignment, $dossier);
            if ($progress->isSubmitted()) {
                return false;
            }
            $progress->markSubmitted($by, null, $at);
            $this->entityManager->flush();

            return true;
        });
    }

    /**
     * A gesture of a student in a dossier that plays a mission (step 2.10, MissionActivityListener):
     * when, and how many tasks are done now - what the live follow-up reads. No trail line: the
     * gesture itself wrote its own. Flushed here.
     */
    public function noteActivity(MissionAssignment $assignment, Dossier $dossier, int $doneNow, \DateTimeImmutable $now): void
    {
        $progress = $this->progress($assignment, $dossier);
        $note = MissionActivity::note($progress->getLastActiveAt(), $progress->getActiveSince(), $progress->getProgressedAt(), $progress->getDoneCount(), $doneNow, $now);
        $progress->noteActivity($note['lastActiveAt'], $note['activeSince'], $note['progressedAt'], $note['doneCount']);
        $this->entityManager->flush();
    }

    private function assignment(Dossier $dossier): MissionAssignment
    {
        return $this->current->assignmentOf($dossier) ?? throw MissionRefused::of(['mission' => 'Ce dossier ne joue aucune mission.']);
    }

    /**
     * The dossier's progress row, made if missing without ever making two (INSERT IGNORE against its
     * UNIQUE key: two first requests of a student at once would otherwise both insert it).
     */
    private function progress(MissionAssignment $assignment, Dossier $dossier): MissionProgress
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT IGNORE INTO mission_progress (assignment_id, dossier_id, declared_tasks, done_count) VALUES (?, ?, ?, 0)',
            [$assignment->getId(), $dossier->getId(), '[]'],
        );

        return $this->progresses->findOneFor($assignment, $dossier) ?? throw new \LogicException('The progress row was just made.');
    }

    /** The same, locked until the transaction ends and read again (a copy read before may be stale). */
    private function lockedProgress(MissionAssignment $assignment, Dossier $dossier): MissionProgress
    {
        $progress = $this->progress($assignment, $dossier);
        $this->entityManager->refresh($progress, LockMode::PESSIMISTIC_WRITE);

        return $progress;
    }

    /**
     * @template T
     *
     * @param callable(): T $gesture
     *
     * @return T
     */
    private function transactional(callable $gesture): mixed
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $result = $gesture();
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();
            throw $failure;
        }

        return $result;
    }
}
