<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Mission\PositioningLevel;
use App\Repository\Mission\MissionAssessmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What the teacher decided on a copy (step 2.11b; conception § 6, « l'enseignant décide, et sa
 * décision seule est conservée »): a level per activity of the mission, by its code, and a comment.
 * Neither the gaps nor the proposed positioning are kept - they are read again from the dossier.
 * Global; written by MissionAssessments alone.
 */
#[ORM\Entity(repositoryClass: MissionAssessmentRepository::class)]
#[ORM\Table(name: 'mission_assessment')]
#[ORM\UniqueConstraint(name: 'uniq_mission_assessment', columns: ['assignment_id', 'dossier_id'])]
class MissionAssessment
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

    /** @var array<string, int> a level (PositioningLevel) per activity code */
    #[ORM\Column(type: Types::JSON)]
    private array $levels = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $comment = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $decidedBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $decidedAt;

    public function __construct(MissionAssignment $assignment, Dossier $dossier, User $decidedBy, \DateTimeImmutable $decidedAt)
    {
        $this->assignment = $assignment;
        $this->dossier = $dossier;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $decidedAt;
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

    /** @return array<string, PositioningLevel> */
    public function getLevels(): array
    {
        $levels = [];
        foreach ($this->levels as $code => $level) {
            $known = PositioningLevel::tryFrom($level);
            if (null !== $known) {
                $levels[(string) $code] = $known;
            }
        }

        return $levels;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function getDecidedBy(): User
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): \DateTimeImmutable
    {
        return $this->decidedAt;
    }

    /** @param array<string, PositioningLevel> $levels */
    public function decide(array $levels, string $comment, User $by, \DateTimeImmutable $at): void
    {
        $this->levels = array_map(static fn (PositioningLevel $level): int => $level->value, $levels);
        $this->comment = $comment;
        $this->decidedBy = $by;
        $this->decidedAt = $at;
    }
}
