<?php

declare(strict_types=1);

namespace App\Repository\Dossier;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Dossier\DossierBuildChunkState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DossierBuildChunk> */
final class DossierBuildChunkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DossierBuildChunk::class);
    }

    /** @return list<DossierBuildChunk> every chunk the construction received, by rank */
    public function findByBuild(DossierBuild $build): array
    {
        return $this->findBy(['build' => $build], ['rank' => 'ASC']);
    }

    /** @return list<DossierBuildChunk> its installed chunks, by rank: what the next one is validated against */
    public function findInstalled(DossierBuild $build): array
    {
        return $this->findBy(['build' => $build, 'state' => DossierBuildChunkState::Installed], ['rank' => 'ASC']);
    }

    /** The chunk being installed, if any: one at a time. */
    public function findInstalling(DossierBuild $build): ?DossierBuildChunk
    {
        return $this->findOneBy(['build' => $build, 'state' => DossierBuildChunkState::Installing], ['rank' => 'ASC']);
    }

    /** The first installed chunk whose pièces wait for the print pass, if any. */
    public function findPrinting(DossierBuild $build): ?DossierBuildChunk
    {
        $chunk = $this->createQueryBuilder('c')
            ->andWhere('c.build = :build')->setParameter('build', $build)
            ->andWhere('c.state = :state')->setParameter('state', DossierBuildChunkState::Installed)
            ->andWhere('c.printRequestedAt IS NOT NULL')
            ->orderBy('c.rank', 'ASC')
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return $chunk instanceof DossierBuildChunk ? $chunk : null;
    }

    public function countReceived(DossierBuild $build): int
    {
        return $this->count(['build' => $build]);
    }
}
