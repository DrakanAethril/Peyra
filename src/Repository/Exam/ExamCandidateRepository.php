<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamCandidate> */
final class ExamCandidateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamCandidate::class);
    }

    /** @return list<ExamCandidate> a session's candidates by name, their copy and student loaded */
    public function findBySession(ExamSession $session): array
    {
        /* @var list<ExamCandidate> */
        return $this->createQueryBuilder('c')
            ->addSelect('u', 'copy', 'd')
            ->join('c.student', 'u')
            ->join('c.copy', 'copy')
            ->leftJoin('copy.dossier', 'd')
            ->andWhere('c.session = :session')->setParameter('session', $session)
            ->orderBy('u.sortName', 'ASC')->addOrderBy('c.id', 'ASC')
            ->getQuery()->getResult();
    }

    public function findOneByCopy(DistributionCopy $copy): ?ExamCandidate
    {
        return $this->findOneBy(['copy' => $copy]);
    }

    /**
     * How many candidates each session has, and how many of them have started.
     *
     * @param list<ExamSession> $sessions
     *
     * @return array<int, array{candidates: int, started: int}> by session id
     */
    public function countsBySession(array $sessions): array
    {
        if ([] === $sessions) {
            return [];
        }
        /** @var list<array{session: int|string, candidates: int|string, started: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('IDENTITY(c.session) AS session', 'COUNT(c.id) AS candidates', 'SUM(CASE WHEN c.startedAt IS NULL THEN 0 ELSE 1 END) AS started')
            ->andWhere('c.session IN (:sessions)')->setParameter('sessions', $sessions)
            ->groupBy('c.session')
            ->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['session']] = ['candidates' => (int) $row['candidates'], 'started' => (int) ($row['started'] ?? 0)];
        }

        return $counts;
    }
}
