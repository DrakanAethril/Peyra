<?php

declare(strict_types=1);

namespace App\Entity\Exam;

use App\Entity\Identity\User;
use App\Repository\Exam\ExamExtensionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Time added to one candidate, with its reason (lot 6, step 6.1d): a row added, never changed. A
 * candidate's extensions are summed when read, stored nowhere.
 */
#[ORM\Entity(repositoryClass: ExamExtensionRepository::class)]
#[ORM\Table(name: 'exam_extension')]
class ExamExtension
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'extensions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ExamCandidate $candidate;

    #[ORM\Column]
    private int $minutes;

    #[ORM\Column(length: 255)]
    private string $reason;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $author;

    #[ORM\Column]
    private \DateTimeImmutable $grantedAt;

    public function __construct(ExamCandidate $candidate, int $minutes, string $reason, User $author, \DateTimeImmutable $grantedAt)
    {
        $this->candidate = $candidate;
        $this->minutes = $minutes;
        $this->reason = mb_substr($reason, 0, 255);
        $this->author = $author;
        $this->grantedAt = $grantedAt;
        $candidate->recordExtension($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCandidate(): ExamCandidate
    {
        return $this->candidate;
    }

    public function getMinutes(): int
    {
        return $this->minutes;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getGrantedAt(): \DateTimeImmutable
    {
        return $this->grantedAt;
    }
}
