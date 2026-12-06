<?php

declare(strict_types=1);

namespace App\Repository\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Enum\Dossier\DistributionCopyState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ExamCandidate> */
final class ExamCandidateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamCandidate::class);
    }

    /** @return list<ExamCandidate> a session's candidates by name, their copy, student and extensions loaded */
    public function findBySession(ExamSession $session): array
    {
        /* @var list<ExamCandidate> */
        return $this->createQueryBuilder('c')
            ->addSelect('u', 'copy', 'd', 'x')
            ->join('c.student', 'u')
            ->join('c.copy', 'copy')
            ->leftJoin('copy.dossier', 'd')
            ->leftJoin('c.extensions', 'x')
            ->andWhere('c.session = :session')->setParameter('session', $session)
            ->orderBy('u.sortName', 'ASC')->addOrderBy('c.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The candidates sitting in these dossiers, with all their clock reads - the session, its
     * suspensions, their extensions -, in one query (ExamLocks).
     *
     * @param list<int> $dossierIds
     *
     * @return list<ExamCandidate>
     */
    public function findByDossierIds(array $dossierIds): array
    {
        if ([] === $dossierIds) {
            return [];
        }

        /* @var list<ExamCandidate> */
        return $this->createQueryBuilder('c')
            ->addSelect('s', 'copy', 'u', 'sus', 'x')
            ->join('c.session', 's')
            ->join('c.copy', 'copy')
            ->join('c.student', 'u')
            ->leftJoin('s.suspensions', 'sus')
            ->leftJoin('c.extensions', 'x')
            ->andWhere('IDENTITY(copy.dossier) IN (:dossiers)')->setParameter('dossiers', $dossierIds)
            ->getQuery()->getResult();
    }

    /**
     * A student's candidacies whose time may still run: started, neither handed in nor written as
     * ended, with all their clock reads (the exam's confinement, « Se connecter en tant que »).
     *
     * @return list<ExamCandidate>
     */
    public function findStartedOpenForStudent(User $student): array
    {
        /* @var list<ExamCandidate> */
        return $this->createQueryBuilder('c')
            ->addSelect('s', 'copy', 'sus', 'x')
            ->join('c.session', 's')
            ->join('c.copy', 'copy')
            ->leftJoin('s.suspensions', 'sus')
            ->leftJoin('c.extensions', 'x')
            ->andWhere('c.student = :student')->setParameter('student', $student)
            ->andWhere('c.startedAt IS NOT NULL')
            ->andWhere('c.submittedAt IS NULL')
            ->andWhere('c.settledAt IS NULL')
            ->andWhere('copy.dossier IS NOT NULL')
            ->getQuery()->getResult();
    }

    /**
     * Notes that the candidate's page was seen at `$now` (lot 6, step 6.1d) - its first sighting kept -
     * unless it was noted since `$since`: one conditional UPDATE, so two tabs asking at once write once.
     * Answers whether this call wrote. Called by ExamCandidates::notePresence() alone.
     */
    public function noteSeen(ExamCandidate $candidate, \DateTimeImmutable $now, \DateTimeImmutable $since): bool
    {
        return 1 === $this->getEntityManager()->createQuery(
            'UPDATE '.ExamCandidate::class.' c SET c.lastSeenAt = :now, c.firstSeenAt = COALESCE(c.firstSeenAt, :now)
             WHERE c.id = :id AND (c.lastSeenAt IS NULL OR c.lastSeenAt < :since)'
        )
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $candidate->getId())
            ->execute();
    }

    /** Whether the dossier's candidate has started - a scalar read: no entity enters the unit of work. */
    public function hasStartedInDossier(int $dossierId): bool
    {
        return null !== $this->createQueryBuilder('c')
            ->select('c.id')
            ->join('c.copy', 'copy')
            ->andWhere('IDENTITY(copy.dossier) = :dossier')->setParameter('dossier', $dossierId)
            ->andWhere('c.startedAt IS NOT NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** Whether a candidate of the distribution's exam has started - a scalar read, like the one above. */
    public function hasStartedInDistribution(Distribution $distribution): bool
    {
        return null !== $this->createQueryBuilder('c')
            ->select('c.id')
            ->join('c.session', 's')
            ->andWhere('s.distribution = :distribution')->setParameter('distribution', $distribution)
            ->andWhere('c.startedAt IS NOT NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** Whether one of the session's candidates has started (its first start was given). */
    public function hasStartedCandidate(ExamSession $session): bool
    {
        return null !== $this->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('c.session = :session')->setParameter('session', $session)
            ->andWhere('c.startedAt IS NOT NULL')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * A student's candidacies whose copy is not made yet (« Mes dossiers » says « en préparation »).
     *
     * @return list<ExamCandidate>
     */
    public function findPendingForStudent(User $student): array
    {
        /* @var list<ExamCandidate> */
        return $this->createQueryBuilder('c')
            ->addSelect('s')
            ->join('c.session', 's')
            ->join('c.copy', 'copy')
            ->andWhere('c.student = :student')->setParameter('student', $student)
            ->andWhere('copy.dossier IS NULL')
            ->andWhere('copy.state IN (:pending)')->setParameter('pending', [DistributionCopyState::Waiting->value, DistributionCopyState::Copying->value])
            ->orderBy('s.scheduledAt', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The sessions holding a candidate whose end is perhaps not written yet: started, not settled.
     *
     * @return list<ExamSession>
     */
    public function sessionsToSettle(): array
    {
        /** @var list<ExamSession> $sessions */
        $sessions = $this->getEntityManager()->createQueryBuilder()
            ->select('s')->from(ExamSession::class, 's')
            ->andWhere('EXISTS (SELECT 1 FROM '.ExamCandidate::class.' c WHERE c.session = s AND c.startedAt IS NOT NULL AND c.settledAt IS NULL)')
            ->orderBy('s.id', 'ASC')
            ->getQuery()->getResult();

        return $sessions;
    }

    public function findOneByCopy(DistributionCopy $copy): ?ExamCandidate
    {
        return $this->findOneBy(['copy' => $copy]);
    }

    /**
     * How many candidates each session has, how many of them have started, how many ends are written.
     *
     * @param list<ExamSession> $sessions
     *
     * @return array<int, array{candidates: int, started: int, settled: int}> by session id
     */
    public function countsBySession(array $sessions): array
    {
        if ([] === $sessions) {
            return [];
        }
        /** @var list<array{session: int|string, candidates: int|string, started: int|string|null, settled: int|string|null}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('IDENTITY(c.session) AS session', 'COUNT(c.id) AS candidates', 'SUM(CASE WHEN c.startedAt IS NULL THEN 0 ELSE 1 END) AS started', 'SUM(CASE WHEN c.settledAt IS NULL THEN 0 ELSE 1 END) AS settled')
            ->andWhere('c.session IN (:sessions)')->setParameter('sessions', $sessions)
            ->groupBy('c.session')
            ->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['session']] = ['candidates' => (int) $row['candidates'], 'started' => (int) ($row['started'] ?? 0), 'settled' => (int) ($row['settled'] ?? 0)];
        }

        return $counts;
    }
}
