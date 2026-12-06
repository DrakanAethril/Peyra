<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Enum\Mission\SageDepositState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SageDeposit> */
final class SageDepositRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SageDeposit::class);
    }

    /** @return list<int> the deposits still to make, the oldest first */
    public function findPendingIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('d')
            ->select('d.id')
            ->andWhere('d.state IN (:waiting)')
            ->setParameter('waiting', [SageDepositState::Pending, SageDepositState::Making])
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /** The deposit whose read-only dossier this is, if it is one. */
    public function findOneByDepositDossier(Dossier $dossier): ?SageDeposit
    {
        return $this->findOneBy(['dossier' => $dossier]);
    }

    /** @return list<SageDeposit> a copy's deposits on a mission, the latest first */
    public function findForCopy(MissionAssignment $assignment, Dossier $copy): array
    {
        return $this->findBy(['assignment' => $assignment, 'copy' => $copy], ['depositedAt' => 'DESC', 'id' => 'DESC']);
    }

    /** The copy's latest deposit on the mission that is not replaced, if any. */
    public function findLatestFor(MissionAssignment $assignment, Dossier $copy): ?SageDeposit
    {
        foreach ($this->findForCopy($assignment, $copy) as $deposit) {
            if (SageDepositState::Replaced !== $deposit->getState()) {
                return $deposit;
            }
        }

        return null;
    }

    /**
     * The copy's latest deposit whose read-only dossier is made - on the mission, or on any mission
     * when none is named (step 8.7). A newer deposit still waiting does not count until it is made:
     * the one before keeps its dossier until then.
     */
    public function findLatestMadeFor(Dossier $copy, ?MissionAssignment $assignment = null): ?SageDeposit
    {
        $query = $this->createQueryBuilder('d')
            ->andWhere('d.copy = :copy')
            ->andWhere('d.dossier IS NOT NULL')
            ->andWhere('d.state != :replaced')
            ->setParameter('copy', $copy)
            ->setParameter('replaced', SageDepositState::Replaced)
            ->orderBy('d.id', 'DESC')
            ->setMaxResults(1);
        if (null !== $assignment) {
            $query->andWhere('d.assignment = :assignment')->setParameter('assignment', $assignment);
        }
        $deposit = $query->getQuery()->getOneOrNullResult();

        return $deposit instanceof SageDeposit ? $deposit : null;
    }

    /** @return list<SageDeposit> every deposit for the copy, on any mission */
    public function findByCopy(Dossier $copy): array
    {
        return $this->findBy(['copy' => $copy], ['id' => 'ASC']);
    }

    /** @return list<SageDeposit> the latest deposit of each copy of the mission's distributions that is not replaced */
    public function findLatestOfMission(int $missionId): array
    {
        /** @var list<SageDeposit> $deposits */
        $deposits = $this->createQueryBuilder('d')
            ->join('d.assignment', 'a')
            ->andWhere('IDENTITY(a.mission) = :mission')
            ->andWhere('d.state != :replaced')
            ->setParameter('mission', $missionId)
            ->setParameter('replaced', SageDepositState::Replaced)
            ->orderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();
        $latest = [];
        foreach ($deposits as $deposit) {
            $key = $deposit->getAssignment()->getId().'-'.$deposit->getCopy()->getId();
            $latest[$key] ??= $deposit;
        }

        return array_values($latest);
    }

    /** @return array<int, SageDeposit> the latest deposit that is not replaced of each copy of an assignment, by copy id */
    public function findLatestByCopy(MissionAssignment $assignment): array
    {
        /** @var list<SageDeposit> $deposits */
        $deposits = $this->createQueryBuilder('d')
            ->andWhere('d.assignment = :assignment')
            ->andWhere('d.state != :replaced')
            ->setParameter('assignment', $assignment)
            ->setParameter('replaced', SageDepositState::Replaced)
            ->orderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();
        $latest = [];
        foreach ($deposits as $deposit) {
            $latest[(int) $deposit->getCopy()->getId()] ??= $deposit;
        }

        return $latest;
    }
}
