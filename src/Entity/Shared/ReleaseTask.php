<?php

declare(strict_types=1);

namespace App\Entity\Shared;

use Doctrine\ORM\Mapping as ORM;

/**
 * A task a release runs once on its own (step 9A.P): the production container's entrypoint asks for
 * it at its first start after the deploy, and the row says it began and when it was done. Done, the
 * task does nothing any more; begun but not done (a failure), the next start takes it up again.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_release_task_name', columns: ['name'])]
class ReleaseTask
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    /** The first run's real time; a run that resumes keeps it. */
    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    /** What the run that finished did, in a few lines; before, what a run that stopped had noted (note()). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $report = null;

    public function __construct(string $name, \DateTimeImmutable $startedAt)
    {
        $this->name = $name;
        $this->startedAt = $startedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getDoneAt(): ?\DateTimeImmutable
    {
        return $this->doneAt;
    }

    public function isDone(): bool
    {
        return null !== $this->doneAt;
    }

    public function getReport(): ?string
    {
        return $this->report;
    }

    public function note(string $report): void
    {
        $this->report = $report;
    }

    public function markDone(\DateTimeImmutable $at, string $report): void
    {
        $this->doneAt = $at;
        $this->report = $report;
    }
}
