<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Exam\ExamEvent;
use App\Entity\Exam\ExamSession;
use App\Enum\Exam\ExamEventKind;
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

    /**
     * A session's lines of these kinds, in the order they were written (the supervision reads the
     * resumptions not yet answered by an extension).
     *
     * @param list<ExamEventKind> $kinds
     *
     * @return list<ExamEvent>
     */
    public function findBySessionAndKinds(ExamSession $session, array $kinds): array
    {
        /* @var list<ExamEvent> */
        return $this->createQueryBuilder('e')
            ->andWhere('e.session = :session')->setParameter('session', $session)
            ->andWhere('e.kind IN (:kinds)')->setParameter('kinds', array_map(static fn (ExamEventKind $kind): string => $kind->value, $kinds))
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getResult();
    }
}
