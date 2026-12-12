<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Mission\MissionAssignment;

/**
 * The mission a dossier plays, as its card in « Mes dossiers » draws it (design-ux.md § 3.2, « mission en
 * cours »): its rank and title, the due date, handed in or late, the correction published. No task: the
 * tasks a dossier ticks are read inside its own context (MissionPlay), never from a list.
 */
final readonly class DossierMissionCard
{
    public function __construct(
        public MissionAssignment $assignment,
        /** « Mission 3 », the rank MissionAssignmentRepository::rankOf() gives. */
        public int $rank,
        public ?\DateTimeImmutable $submittedAt,
        public bool $late,
    ) {
    }

    public function title(): string
    {
        return $this->assignment->getMission()->getTitle();
    }

    public function onSage(): bool
    {
        return $this->assignment->getMission()->isOnSage();
    }

    public function dueAt(): \DateTimeImmutable
    {
        return $this->assignment->getDueAt();
    }

    public function correctionPublished(): bool
    {
        return $this->assignment->isCorrectionPublished();
    }
}
