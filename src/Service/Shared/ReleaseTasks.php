<?php

declare(strict_types=1);

namespace App\Service\Shared;

use App\Entity\Shared\ReleaseTask;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The bookkeeping of the tasks a release runs once on its own (step 9A.P, reused by step 10.P): the row
 * that says a task began, then that it was done and what it did. The production entrypoint runs each task's
 * command after the migrations; the task itself decides what it does, this only remembers it.
 */
final readonly class ReleaseTasks
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(string $name): ?ReleaseTask
    {
        return $this->entityManager->getRepository(ReleaseTask::class)->findOneBy(['name' => $name]);
    }

    /** The task's row, written now if this is its first run (a run that resumes keeps the first one's); its id. */
    public function begin(string $name, \DateTimeImmutable $now): int
    {
        $task = $this->find($name);
        if (null === $task) {
            $task = new ReleaseTask($name, $now);
            $this->entityManager->persist($task);
            $this->entityManager->flush();
        }

        return $task->getId() ?? throw new \LogicException('The task was saved.');
    }

    /** Marks the task done, with what it did in a few lines; read afresh, the caller may have cleared the unit of work. */
    public function finish(int $id, \DateTimeImmutable $now, string $report): void
    {
        $task = $this->entityManager->find(ReleaseTask::class, $id) ?? throw new \LogicException('The task was saved.');
        $task->markDone($now, $report);
        $this->entityManager->flush();
    }
}
