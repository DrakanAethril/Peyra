<?php

declare(strict_types=1);

namespace App\Entity\Exam;

use App\Entity\Identity\User;
use App\Entity\Shared\AppendOnly;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Exam\ExamEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A line of an exam's journal (lot 6, step 6.1): the session, the candidate it concerns if any, what
 * happened, the real time, who (an account, or a command's name), a French sentence and details.
 * Written by the exam's doors alone (ExamJournal), never changed nor deleted.
 */
#[ORM\Entity(repositoryClass: ExamEventRepository::class)]
#[ORM\Table(name: 'exam_event')]
#[ORM\Index(name: 'idx_exam_event_session_time', columns: ['session_id', 'occurred_at'])]
class ExamEvent implements AppendOnly
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ExamSession $session;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?ExamCandidate $candidate;

    #[ORM\Column(length: 32, enumType: ExamEventKind::class)]
    private ExamEventKind $kind;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    #[ORM\ManyToOne]
    private ?User $actor;

    #[ORM\Column(length: 190)]
    private string $actorName;

    #[ORM\Column(length: 255)]
    private string $sentence;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $details;

    /** @param array<string, mixed> $details */
    public function __construct(ExamSession $session, ?ExamCandidate $candidate, ExamEventKind $kind, \DateTimeImmutable $occurredAt, User|string $actor, string $sentence, array $details = [])
    {
        $this->session = $session;
        $this->candidate = $candidate;
        $this->kind = $kind;
        $this->occurredAt = $occurredAt;
        $this->actor = $actor instanceof User ? $actor : null;
        $this->actorName = mb_substr($actor instanceof User ? $actor->getDisplayName() : $actor, 0, 190);
        $this->sentence = mb_substr($sentence, 0, 255);
        $this->details = $details;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSession(): ExamSession
    {
        return $this->session;
    }

    public function getCandidate(): ?ExamCandidate
    {
        return $this->candidate;
    }

    public function getKind(): ExamEventKind
    {
        return $this->kind;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getActorName(): string
    {
        return $this->actorName;
    }

    public function getSentence(): string
    {
        return $this->sentence;
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }
}
