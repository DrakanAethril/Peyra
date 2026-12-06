<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Exam\ExamSession;
use App\Entity\Exam\ExamSuspension;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamSuspension> */
final class ExamSuspensionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamSuspension::class);
    }

    /**
     * Those of these sessions that a suspension still holds.
     *
     * @param list<ExamSession> $sessions
     *
     * @return list<int> session ids
     */
    public function suspendedAmong(array $sessions): array
    {
        if ([] === $sessions) {
            return [];
        }
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('DISTINCT IDENTITY(s.session)')
            ->andWhere('s.session IN (:sessions)')->setParameter('sessions', $sessions)
            ->andWhere('s.endedAt IS NULL')
            ->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
