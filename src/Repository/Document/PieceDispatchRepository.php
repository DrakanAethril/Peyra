<?php

declare(strict_types=1);

namespace App\Repository\Document;

use App\Entity\Document\PieceDispatch;
use App\Entity\Dossier\Distribution;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PieceDispatch> */
final class PieceDispatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PieceDispatch::class);
    }

    /** @return list<PieceDispatch> the pièces sent to a distribution's dossiers, the latest first */
    public function findByDistribution(Distribution $distribution): array
    {
        return $this->findBy(['distribution' => $distribution], ['sentAt' => 'DESC', 'id' => 'DESC']);
    }

    /** @return list<int> the dispatches with dossiers still to serve, the oldest first */
    public function findRunningIds(): array
    {
        $ids = $this->createQueryBuilder('d')
            ->select('d.id')
            ->andWhere("d.pending <> '[]'")
            ->orderBy('d.id', 'ASC')
            ->getQuery()->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
    }
}
