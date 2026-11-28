<?php

declare(strict_types=1);

namespace App\Entity\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Mission\MissionCommentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A comment a teacher leaves on a dossier from the follow-up of a mission (step 2.10;
 * design-ux.md § 4.10), read by its student in the mission's panel. Global, like MissionProgress: a
 * return to a restore point does not take back what the teacher said. Written by MissionComments
 * alone, never changed; the moment it was posted is real time (audit).
 */
#[ORM\Entity(repositoryClass: MissionCommentRepository::class)]
#[ORM\Table(name: 'mission_comment')]
#[ORM\Index(name: 'idx_mission_comment_dossier', columns: ['assignment_id', 'dossier_id'])]
class MissionComment
{
    public const int MAX_LENGTH = 2000;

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

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $postedAt;

    public function __construct(MissionAssignment $assignment, Dossier $dossier, User $author, string $body, \DateTimeImmutable $postedAt)
    {
        $this->assignment = $assignment;
        $this->dossier = $dossier;
        $this->author = $author;
        $this->body = $body;
        $this->postedAt = $postedAt;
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

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getPostedAt(): \DateTimeImmutable
    {
        return $this->postedAt;
    }
}
