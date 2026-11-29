<?php

declare(strict_types=1);

namespace App\Repository\Closing;

use App\Entity\Closing\InventoryWork;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Enum\Closing\InventoryWorkKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<InventoryWork>
 */
final class InventoryWorkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InventoryWork::class);
    }

    public function findOne(Dossier $dossier, Exercise $exercise, InventoryWorkKind $kind): ?InventoryWork
    {
        return $this->findOneBy(['dossier' => $dossier, 'exercise' => $exercise, 'kind' => $kind]);
    }

    /** @return list<InventoryWork> the exercise's cycles that keep hypotheses */
    public function findByExercise(Dossier $dossier, Exercise $exercise): array
    {
        return $this->findBy(['dossier' => $dossier, 'exercise' => $exercise]);
    }

    /**
     * The latest cycle of that kind in an exercise starting on or before `$start`: the loans carry over
     * from one inventory to the next until the next one records its own.
     */
    public function findLatestUpTo(Dossier $dossier, InventoryWorkKind $kind, \DateTimeImmutable $start): ?InventoryWork
    {
        $found = $this->createQueryBuilder('w')
            ->join('w.exercise', 'x')
            ->andWhere('w.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('w.kind = :kind')->setParameter('kind', $kind)
            ->andWhere('x.startsOn <= :start')->setParameter('start', $start, 'date_immutable')
            ->orderBy('x.startsOn', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->getResult();

        return \is_array($found) && ($found[0] ?? null) instanceof InventoryWork ? $found[0] : null;
    }
}
