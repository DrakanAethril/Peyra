<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamEvent;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Enum\Exam\ExamEventKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes a line of an exam's journal (lot 6, step 6.1): called by the exam's doors alone (ExamSessions,
 * ExamCandidates, ExamSettlements), which flush with their gesture. `$at` is the real time the door was
 * given: nothing here reads the clock.
 */
final readonly class ExamJournal
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @param array<string, mixed> $details */
    public function record(ExamSession $session, ?ExamCandidate $candidate, ExamEventKind $kind, \DateTimeImmutable $at, User|string $actor, string $sentence, array $details = []): ExamEvent
    {
        $event = new ExamEvent($session, $candidate, $kind, $at, $actor, $sentence, $details);
        $this->entityManager->persist($event);

        return $event;
    }
}
