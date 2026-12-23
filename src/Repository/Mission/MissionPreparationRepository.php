<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Mission\MissionPreparationState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionPreparation> */
final class MissionPreparationRepository extends ServiceEntityRepository
{
    private const array PENDING = [MissionPreparationState::Waiting, MissionPreparationState::Preparing];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionPreparation::class);
    }

    /** @return list<int> the preparations still to make, the oldest asked first */
    public function findPendingIds(): array
    {
        /** @var list<int> $ids */
        $ids = $this->createQueryBuilder('p')
            ->select('p.id')
            ->andWhere('p.state IN (:pending)')->setParameter('pending', self::PENDING)
            ->orderBy('p.id', 'ASC')
            ->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /** Whether dossiers of the distribution are still being prepared for a mission. */
    public function hasPendingIn(Distribution $distribution): bool
    {
        return [] !== $this->createQueryBuilder('p')
            ->select('p.id')->join('p.assignment', 'a')
            ->andWhere('a.distribution = :distribution')->setParameter('distribution', $distribution)
            ->andWhere('p.state IN (:pending)')->setParameter('pending', self::PENDING)
            ->setMaxResults(1)
            ->getQuery()->getSingleColumnResult();
    }

    /** The preparation a dossier waits for before anybody opens it, if any. */
    public function findPendingFor(Dossier $dossier): ?MissionPreparation
    {
        return $this->findOneBy(['dossier' => $dossier, 'state' => self::PENDING], ['id' => 'ASC']);
    }

    /**
     * How many dossiers of each giving wait, and how many failed.
     *
     * @param list<MissionAssignment> $assignments
     *
     * @return array<int, array{pending: int, failed: int, ready: int}> by assignment id, those with a preparation alone
     */
    public function countByAssignment(array $assignments): array
    {
        if ([] === $assignments) {
            return [];
        }
        /** @var list<array{assignment: int|string, state: MissionPreparationState, many: int|string}> $rows */
        $rows = $this->createQueryBuilder('p')
            ->select('IDENTITY(p.assignment) AS assignment', 'p.state AS state', 'COUNT(p.id) AS many')
            ->andWhere('p.assignment IN (:assignments)')->setParameter('assignments', $assignments)
            ->groupBy('p.assignment, p.state')
            ->getQuery()->getResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['assignment']] ??= ['pending' => 0, 'failed' => 0, 'ready' => 0];
            $field = $row['state']->isPending() ? 'pending' : (MissionPreparationState::Failed === $row['state'] ? 'failed' : 'ready');
            $counts[(int) $row['assignment']][$field] += (int) $row['many'];
        }

        return $counts;
    }

    /** @return list<MissionPreparation> in the order they were asked */
    public function findByAssignment(MissionAssignment $assignment): array
    {
        return $this->findBy(['assignment' => $assignment], ['id' => 'ASC']);
    }

    /**
     * The preparations of these dossiers that are not ready, in the order they were asked.
     *
     * @param list<int> $dossierIds
     *
     * @return array<int, list<MissionPreparation>> by dossier id
     */
    public function findUnreadyByDossier(array $dossierIds): array
    {
        if ([] === $dossierIds) {
            return [];
        }
        /** @var list<MissionPreparation> $rows */
        $rows = $this->createQueryBuilder('p')
            ->addSelect('a', 'm')->join('p.assignment', 'a')->join('a.mission', 'm')
            ->andWhere('p.dossier IN (:dossiers)')->setParameter('dossiers', $dossierIds)
            ->andWhere('p.state <> :ready')->setParameter('ready', MissionPreparationState::Ready)
            ->orderBy('p.id', 'ASC')
            ->getQuery()->getResult();
        $byDossier = [];
        foreach ($rows as $row) {
            $byDossier[(int) $row->getDossier()->getId()][] = $row;
        }

        return $byDossier;
    }
}
