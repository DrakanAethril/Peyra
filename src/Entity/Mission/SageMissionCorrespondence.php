<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Identity\User;
use App\Enum\Mission\SageCodeKind;
use App\Repository\Mission\SageMissionCorrespondenceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A correspondence the teacher imposed for a mission played on Sage (lot 8; conception § 15): this
 * code of Sage stands for that code of the dossier in every deposit of the mission, whatever the
 * rule says. Global, like the mission. Read by SageDeposits as SageDecision.
 */
#[ORM\Entity(repositoryClass: SageMissionCorrespondenceRepository::class)]
#[ORM\Table(name: 'sage_mission_correspondence')]
#[ORM\UniqueConstraint(name: 'uniq_sage_mission_correspondence', columns: ['mission_id', 'kind', 'code'])]
class SageMissionCorrespondence
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Mission $mission;

    #[ORM\Column(length: 16, enumType: SageCodeKind::class)]
    private SageCodeKind $kind;

    /** The code of Sage, as SageCorrespondenceRules::key() writes it. */
    #[ORM\Column(length: 64)]
    private string $code;

    /** An account's number, a third party's code, a journal's code of the dossier. */
    #[ORM\Column(length: 64)]
    private string $target;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $decidedBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $decidedAt;

    public function __construct(Mission $mission, SageCodeKind $kind, string $code, string $target, User $decidedBy, \DateTimeImmutable $decidedAt)
    {
        $this->mission = $mission;
        $this->kind = $kind;
        $this->code = $code;
        $this->target = $target;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $decidedAt;
    }

    /** Decided again: another target, by whom and when. */
    public function retarget(string $target, User $decidedBy, \DateTimeImmutable $decidedAt): void
    {
        $this->target = $target;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $decidedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMission(): Mission
    {
        return $this->mission;
    }

    public function getKind(): SageCodeKind
    {
        return $this->kind;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getDecidedBy(): User
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): \DateTimeImmutable
    {
        return $this->decidedAt;
    }
}
