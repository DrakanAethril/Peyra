<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Repository\Mission\MissionStartRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a dossier stood when a mission was given to its distribution (step 2.11b): the fingerprints
 * of the entries it held (an entry's fingerprint, as the answer key reads it) and the pièces it had
 * already processed (PieceComparator::arrivalKey()). The compared correction reads what the student
 * added since - a mission « s'enchaîne sur la précédente », whose entries are not this one's. Global,
 * written once by MissionStarts, never moved by a return to a restore point.
 */
#[ORM\Entity(repositoryClass: MissionStartRepository::class)]
#[ORM\Table(name: 'mission_start')]
#[ORM\UniqueConstraint(name: 'uniq_mission_start', columns: ['assignment_id', 'dossier_id'])]
class MissionStart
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

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $entries;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $handledPieces;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $takenAt;

    /**
     * @param list<string> $entries
     * @param list<string> $handledPieces
     */
    public function __construct(MissionAssignment $assignment, Dossier $dossier, array $entries, array $handledPieces, \DateTimeImmutable $takenAt)
    {
        $this->assignment = $assignment;
        $this->dossier = $dossier;
        $this->entries = $entries;
        $this->handledPieces = $handledPieces;
        $this->takenAt = $takenAt;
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

    /** @return list<string> */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /** @return list<string> */
    public function getHandledPieces(): array
    {
        return $this->handledPieces;
    }

    public function getTakenAt(): \DateTimeImmutable
    {
        return $this->takenAt;
    }
}
