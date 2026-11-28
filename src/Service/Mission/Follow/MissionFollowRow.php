<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\FollowState;
use App\Service\Mission\Play\MissionTaskStates;

/**
 * One dossier on the class's board of a mission (step 2.10).
 *
 * @phpstan-import-type TaskState from MissionTaskStates
 */
final readonly class MissionFollowRow
{
    /**
     * @param list<string>    $members a group's students (« Nom Prénom »), empty for a student's dossier
     * @param list<TaskState> $tasks
     */
    public function __construct(
        public Dossier $dossier,
        public string $sortName,
        public string $displayName,
        public array $members,
        public array $tasks,
        public int $done,
        public ?\DateTimeImmutable $lastActiveAt,
        public FollowState $state,
        public ?int $blockedMinutes,
        public int $unbalanced,
        public int $discarded,
        public ?\DateTimeImmutable $submittedAt,
        public bool $late,
        public int $comments,
    ) {
    }

    /** « 2 tâches faites sur 5 », what the segments say to a screen reader. */
    public function tasksSentence(): string
    {
        $total = \count($this->tasks);

        return \sprintf('%d %s sur %d', $this->done, $this->done > 1 ? 'tâches faites' : 'tâche faite', $total);
    }
}
