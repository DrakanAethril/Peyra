<?php

declare(strict_types=1);

namespace App\Entity\Exam;

use App\Entity\Identity\User;
use App\Repository\Exam\ExamSuspensionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A suspension of a whole session for a collective incident (lot 6, step 6.1d): a row added, never
 * changed but for its end. How long the session was suspended is read from these rows, stored nowhere.
 */
#[ORM\Entity(repositoryClass: ExamSuspensionRepository::class)]
#[ORM\Table(name: 'exam_suspension')]
class ExamSuspension
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'suspensions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ExamSession $session;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(length: 255)]
    private string $reason;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $author;

    public function __construct(ExamSession $session, \DateTimeImmutable $startedAt, string $reason, User $author)
    {
        $this->session = $session;
        $this->startedAt = $startedAt;
        $this->reason = mb_substr($reason, 0, 255);
        $this->author = $author;
        $session->recordSuspension($this);
    }

    /** Its end, once (ExamSessions::resume()). */
    public function end(\DateTimeImmutable $at): void
    {
        if (null !== $this->endedAt || $at < $this->startedAt) {
            throw new \LogicException('A suspension ends once, after its start.');
        }
        $this->endedAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSession(): ExamSession
    {
        return $this->session;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function isOpen(): bool
    {
        return null === $this->endedAt;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }
}
