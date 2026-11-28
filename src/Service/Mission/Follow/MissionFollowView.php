<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Mission\MissionAssignment;
use App\Enum\Mission\FollowState;

/** The class's board of a mission (step 2.10): its rows and how many stand where. */
final readonly class MissionFollowView
{
    /** @param list<MissionFollowRow> $rows */
    public function __construct(public MissionAssignment $assignment, public array $rows)
    {
    }

    public function count(?FollowState $state = null): int
    {
        return \count(null === $state ? $this->rows : array_filter($this->rows, static fn (MissionFollowRow $row): bool => $row->state === $state));
    }

    /** @return array<string, int> how many rows stand in each state, by FollowState value */
    public function counts(): array
    {
        $counts = [];
        foreach (FollowState::cases() as $state) {
            $counts[$state->value] = $this->count($state);
        }

        return $counts;
    }

    /** @return list<MissionFollowRow> */
    public function filtered(?FollowState $state): array
    {
        return null === $state ? $this->rows : array_values(array_filter($this->rows, static fn (MissionFollowRow $row): bool => $row->state === $state));
    }

    /** « 17 % »: the share handed in, whole. */
    public function submittedPercent(): int
    {
        $total = $this->count();

        return 0 === $total ? 0 : intdiv(100 * $this->count(FollowState::Submitted), $total);
    }
}
