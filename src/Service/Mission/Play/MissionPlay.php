<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionProgress;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionCommentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Security\Voter\DossierVoter;
use App\Security\Voter\SageDepositVoter;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Sage\SageDepositTarget;
use App\Service\Shared\Assistance\StudentAssistanceLevels;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The mission a dossier plays, as its banner and panel read it (step 2.9b): the tasks and where each
 * stands, the declared ones from MissionProgress, the detected ones from the dossier (MissionDetections),
 * the due date, the level in force, the teacher's comments (step 2.10). Null without a mission. Read inside the dossier's context.
 *
 * @phpstan-import-type TaskState from MissionTaskStates
 */
final readonly class MissionPlay
{
    public function __construct(
        private CurrentMission $current,
        private MissionAssignmentRepository $assignments,
        private MissionProgressRepository $progresses,
        private MissionDetections $detections,
        private MissionCommentRepository $comments,
        private StudentAssistanceLevels $levels,
        private SageDepositRepository $deposits,
        private Security $security,
    ) {
    }

    public function view(Dossier $dossier, \DateTimeImmutable $now): ?MissionPlayView
    {
        $assignment = $this->current->assignmentOf($dossier);
        if (null === $assignment) {
            return null;
        }
        $mission = $assignment->getMission();
        $progress = $this->progresses->findOneFor($assignment, $dossier);
        $me = $this->security->getUser();
        $onSage = $mission->isOnSage();
        $canPlay = $me instanceof User && $me->isStudent() && $this->security->isGranted(DossierVoter::EDIT, $dossier);

        return new MissionPlayView(
            $mission,
            $assignment,
            $this->assignments->rankOf($assignment),
            $this->tasks($assignment, $dossier, $progress),
            $progress,
            $this->levels->for($dossier),
            null === $progress?->getSubmittedAt() && $assignment->getDueAt() < $now,
            $canPlay,
            $this->comments->findFor($assignment, $dossier),
            $onSage,
            $onSage && $canPlay && $this->security->isGranted(SageDepositVoter::DEPOSIT, new SageDepositTarget($assignment, $dossier)),
            $onSage ? $this->deposits->findLatestFor($assignment, $dossier) : null,
        );
    }

    /**
     * Where each task stands in the dossier (read in its context).
     *
     * @return list<TaskState>
     */
    public function tasks(MissionAssignment $assignment, Dossier $dossier, ?MissionProgress $progress): array
    {
        $tasks = $assignment->getMission()->getTasks();
        $checks = array_values(array_unique(array_map(static fn (array $task): string => $task['check'], $tasks)));

        return MissionTaskStates::of($tasks, $progress?->getDeclaredTasks() ?? [], $this->detections->of($dossier, array_map(MissionTaskCheck::from(...), $checks)));
    }
}
