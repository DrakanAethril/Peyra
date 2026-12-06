<?php

declare(strict_types=1);

namespace App\Entity\Exam;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Exam\ExamCandidateRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A student sitting an exam session (lot 6, step 6.1a): their fresh copy (the distribution's line, its
 * dossier once made), their extra time in percent (taken from their aménagements at the preparation,
 * changed until their start) and the facts of their time - start, hand-in, presence, what the deadline
 * wrote, absence -, each a real time written once by the exam's doors. Their state is read from these
 * facts at each request, never stored.
 */
#[ORM\Entity(repositoryClass: ExamCandidateRepository::class)]
#[ORM\Table(name: 'exam_candidate')]
#[ORM\UniqueConstraint(name: 'uniq_exam_candidate', columns: ['session_id', 'student_id'])]
class ExamCandidate
{
    public const int MAX_EXTRA_TIME = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ExamSession $session;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $student;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DistributionCopy $copy;

    /** 0 to 100: 33 for a third more. */
    #[ORM\Column]
    private int $extraTimePercent;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    /** When what the deadline decided was written (journal, mission handed in): step 6.1b. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    /** Never started when the session was closed (step 6.1d). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $absentAt = null;

    public function __construct(ExamSession $session, User $student, DistributionCopy $copy, int $extraTimePercent)
    {
        if ($copy->getStudent() !== $student || $copy->getDistribution() !== $session->getDistribution()) {
            throw new \LogicException('A candidate sits in their own copy of the exam’s distribution.');
        }
        $this->session = $session;
        $this->student = $student;
        $this->copy = $copy;
        $this->setExtraTimePercent($extraTimePercent);
    }

    public function setExtraTimePercent(int $percent): void
    {
        if ($percent < 0 || $percent > self::MAX_EXTRA_TIME) {
            throw new \LogicException('Extra time is 0 to 100 %.');
        }
        if ($this->hasStarted()) {
            throw new \LogicException('A candidate’s extra time is fixed by their start.');
        }
        $this->extraTimePercent = $percent;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSession(): ExamSession
    {
        return $this->session;
    }

    public function getStudent(): User
    {
        return $this->student;
    }

    public function getCopy(): DistributionCopy
    {
        return $this->copy;
    }

    public function getDossier(): ?Dossier
    {
        return $this->copy->getDossier();
    }

    public function getExtraTimePercent(): int
    {
        return $this->extraTimePercent;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function hasStarted(): bool
    {
        return null !== $this->startedAt;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getFirstSeenAt(): ?\DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getSettledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function getAbsentAt(): ?\DateTimeImmutable
    {
        return $this->absentAt;
    }
}
