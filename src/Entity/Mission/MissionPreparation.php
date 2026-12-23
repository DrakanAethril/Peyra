<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\MissionPreparationState;
use App\Repository\Mission\MissionPreparationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One dossier to bring to the state a mission begins in, before its student opens it (step 12.4, MissionPrelude): written
 * with the gift - or with the copy, for a dossier made after it -, prepared in the background by MissionPreparations.
 * While it is pending nobody opens the dossier (MissionPreparationListener); while it is not ready, that mission is not
 * the dossier's (MissionAssignmentRepository::findCurrentFor()). A dossier without such a row has nothing to wait for.
 */
#[ORM\Entity(repositoryClass: MissionPreparationRepository::class)]
#[ORM\Table(name: 'mission_preparation')]
#[ORM\UniqueConstraint(name: 'uniq_mission_preparation', columns: ['assignment_id', 'dossier_id'])]
#[ORM\Index(name: 'idx_mission_preparation_state', columns: ['state'])]
class MissionPreparation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MissionAssignment $assignment;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Dossier $dossier;

    #[ORM\Column(length: 16, enumType: MissionPreparationState::class)]
    private MissionPreparationState $state = MissionPreparationState::Waiting;

    /** What the last attempt stopped on, for the teacher. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reason = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $askedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(MissionAssignment $assignment, Dossier $dossier, \DateTimeImmutable $askedAt)
    {
        $this->assignment = $assignment;
        $this->dossier = $dossier;
        $this->askedAt = $askedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAssignment(): MissionAssignment
    {
        return $this->assignment;
    }

    public function getDossier(): Dossier
    {
        return $this->dossier;
    }

    public function getState(): MissionPreparationState
    {
        return $this->state;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getAskedAt(): \DateTimeImmutable
    {
        return $this->askedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function markPreparing(): void
    {
        $this->state = MissionPreparationState::Preparing;
    }

    public function markReady(\DateTimeImmutable $at): void
    {
        $this->state = MissionPreparationState::Ready;
        $this->reason = null;
        $this->finishedAt = $at;
    }

    public function markFailed(string $reason, \DateTimeImmutable $at): void
    {
        $this->state = MissionPreparationState::Failed;
        $this->reason = $reason;
        $this->finishedAt = $at;
    }

    /** « Relancer »: it waits again. */
    public function retry(): void
    {
        $this->state = MissionPreparationState::Waiting;
        $this->reason = null;
        $this->finishedAt = null;
    }
}
