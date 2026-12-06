<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Mission\MissionAssignment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamSession> */
final class ExamSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamSession::class);
    }

    /** @return list<ExamSession> a class's sessions, the latest scheduled first */
    public function findByClass(SchoolClass $class): array
    {
        /* @var list<ExamSession> */
        return $this->createQueryBuilder('s')
            ->addSelect('m', 'a')
            ->join('s.mission', 'm')
            ->join('s.author', 'a')
            ->andWhere('s.schoolClass = :class')->setParameter('class', $class)
            ->orderBy('s.scheduledAt', 'DESC')->addOrderBy('s.id', 'DESC')
            ->getQuery()->getResult();
    }

    public function findOneByDistribution(Distribution $distribution): ?ExamSession
    {
        return $this->findOneBy(['distribution' => $distribution]);
    }

    public function findOneByAssignment(MissionAssignment $assignment): ?ExamSession
    {
        return $this->findOneBy(['assignment' => $assignment]);
    }

    public function findOneByPrepareKey(string $key): ?ExamSession
    {
        return $this->findOneBy(['prepareKey' => $key]);
    }

    /**
     * The sessions of these distributions, by distribution id (Bibliothèque › Distribution).
     *
     * @param list<Distribution> $distributions
     *
     * @return array<int, ExamSession>
     */
    public function byDistribution(array $distributions): array
    {
        if ([] === $distributions) {
            return [];
        }
        $byId = [];
        /** @var list<ExamSession> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->andWhere('s.distribution IN (:distributions)')->setParameter('distributions', $distributions)
            ->getQuery()->getResult();
        foreach ($sessions as $session) {
            $byId[(int) $session->getDistribution()->getId()] = $session;
        }

        return $byId;
    }

    /**
     * The ids of the mission assignments that give a mission to an exam, among a class's.
     *
     * @return list<int>
     */
    public function assignmentIdsOf(SchoolClass $class): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.assignment)')
            ->andWhere('s.schoolClass = :class')->setParameter('class', $class)
            ->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
