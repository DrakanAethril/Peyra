<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Exam\ExamEvent;
use App\Entity\Exam\ExamSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamEvent> */
final class ExamEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamEvent::class);
    }

    /** @return list<ExamEvent> a session's journal, the oldest first */
    public function findBySession(ExamSession $session): array
    {
        return $this->findBy(['session' => $session], ['occurredAt' => 'ASC', 'id' => 'ASC']);
    }
}
