<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionComment;
use App\Entity\Mission\MissionProgress;
use App\Entity\Mission\SageDeposit;
use App\Enum\Accounting\AssistanceLevel;

/**
 * What the mission banner and its panel draw in a dossier (step 2.9b; design-ui.md § 4.3,
 * design-ux.md § 2.3).
 *
 * @phpstan-import-type TaskState from MissionTaskStates
 */
final readonly class MissionPlayView
{
    /** @param list<TaskState> $tasks */
    public function __construct(
        public Mission $mission,
        public MissionAssignment $assignment,
        public int $rank,
        public array $tasks,
        public ?MissionProgress $progress,
        public AssistanceLevel $level,
        public bool $late,
        /** The person may tick the tasks and hand the mission in: a student who works in the dossier. */
        public bool $canPlay,
        /** @var list<MissionComment> the teacher's comments from the follow-up, the newest first */
        public array $comments = [],
        /** The mission is played on Sage: handed in by depositing its export (step 8.4), not by « Rendre la mission ». */
        public bool $onSage = false,
        /** The student may deposit an export now (SageDepositVoter::DEPOSIT). */
        public bool $canDeposit = false,
        /** The copy's latest deposit on the mission, if any. */
        public ?SageDeposit $deposit = null,
    ) {
    }

    public function doneCount(): int
    {
        return \count(array_filter($this->tasks, static fn (array $task): bool => $task['done']));
    }

    /** The rank (from 1) of the current task, null once every task is done. */
    public function currentRank(): ?int
    {
        foreach ($this->tasks as $i => $task) {
            if ($task['current']) {
                return $i + 1;
            }
        }

        return null;
    }

    /** @return TaskState|null */
    public function currentTask(): ?array
    {
        foreach ($this->tasks as $task) {
            if ($task['current']) {
                return $task;
            }
        }

        return null;
    }

    public function submitted(): bool
    {
        return null !== $this->progress && $this->progress->isSubmitted();
    }
}
