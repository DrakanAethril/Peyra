<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Mission\MissionPreparationState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionAssignment> */
final class MissionAssignmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionAssignment::class);
    }

    /** @return list<MissionAssignment> the distributions a mission was given to, the latest first */
    public function findByMission(Mission $mission): array
    {
        return $this->findBy(['mission' => $mission], ['givenAt' => 'DESC', 'id' => 'DESC']);
    }

    /** @return list<MissionAssignment> the missions given to the distributions of a class, the latest first */
    public function findByClass(SchoolClass $class): array
    {
        /* @var list<MissionAssignment> */
        return $this->createQueryBuilder('a')
            ->addSelect('m', 'd')
            ->join('a.mission', 'm')
            ->join('a.distribution', 'd')
            ->andWhere('d.schoolClass = :class')->setParameter('class', $class)
            ->orderBy('a.givenAt', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getResult();
    }

    /**
     * The missions a distribution was given, the first given first, read for a dossier being copied (review 12.R): a locking
     * read, which sees a gift made since the copy began - its transaction reads everything else as it was then - and holds
     * the next one back until the copy is there for it to find.
     *
     * @return list<MissionAssignment>
     */
    public function lockGivenTo(Distribution $distribution): array
    {
        /* @var list<MissionAssignment> */
        return $this->createQueryBuilder('a')
            ->andWhere('a.distribution = :distribution')
            ->setParameter('distribution', $distribution)
            ->orderBy('a.givenAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_READ)
            ->getResult();
    }

    public function findOneFor(Mission $mission, Distribution $distribution): ?MissionAssignment
    {
        return $this->findOneBy(['mission' => $mission, 'distribution' => $distribution]);
    }

    /** « Mission 3 »: the rank of a giving among the missions given to its distribution, by date. */
    public function rankOf(MissionAssignment $assignment): int
    {
        $count = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.distribution = :distribution')->setParameter('distribution', $assignment->getDistribution())
            ->andWhere('a.givenAt < :at OR (a.givenAt = :at AND a.id <= :id)')
            ->setParameter('at', $assignment->getGivenAt())->setParameter('id', $assignment->getId())
            ->getQuery()->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 1;
    }

    /**
     * The mission a dossier plays now: the latest given to the distribution that made it - once the dossier is ready
     * for it (MissionPreparation, step 12.4): until then it plays the one before.
     */
    public function findCurrentFor(Dossier $dossier): ?MissionAssignment
    {
        /* @var MissionAssignment|null */
        return $this->createQueryBuilder('a')
            ->addSelect('m')->join('a.mission', 'm')
            ->join(DistributionCopy::class, 'c', 'WITH', 'c.distribution = a.distribution')
            ->andWhere('c.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('NOT EXISTS (SELECT p.id FROM '.MissionPreparation::class.' p WHERE p.assignment = a AND p.dossier = c.dossier AND p.state <> :ready)')
            ->setParameter('ready', MissionPreparationState::Ready)
            ->orderBy('a.givenAt', 'DESC')->addOrderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }
}
