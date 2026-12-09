<?php

declare(strict_types=1);

namespace App\Repository\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DossierBuild> */
final class DossierBuildRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DossierBuild::class);
    }

    /** How many of the teacher's constructions are « en construction » (the quota of three, conception § 17.7.7). */
    public function countBuilding(User $author): int
    {
        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.id)')
            ->andWhere('b.author = :author')
            ->andWhere('b.state = :state')
            ->setParameter('author', $author)
            ->setParameter('state', DossierBuildState::Building->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findOneByTemplate(Dossier $template): ?DossierBuild
    {
        return $this->findOneBy(['template' => $template]);
    }

    /**
     * The constructions of those templates, by template id (the library's badge and link: one query for every card).
     *
     * @param list<Dossier> $templates
     *
     * @return array<int, DossierBuild>
     */
    public function findByTemplates(array $templates): array
    {
        if ([] === $templates) {
            return [];
        }
        $found = [];
        foreach ($this->findBy(['template' => $templates]) as $build) {
            $found[(int) $build->getTemplate()->getId()] = $build;
        }

        return $found;
    }

    /** @return list<int> the constructions with a chunk still being installed, or pièces still to print, the oldest first */
    public function findInstallingIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->getEntityManager()->createQuery('SELECT DISTINCT IDENTITY(c.build) AS build FROM App\Entity\Dossier\DossierBuildChunk c WHERE c.state = :state OR c.printRequestedAt IS NOT NULL ORDER BY build')
            ->setParameter('state', DossierBuildChunkState::Installing->value)
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /** @return list<int> the constructions whose automatic check is asked, the oldest first */
    public function findCheckingIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('b')
            ->select('b.id')
            ->andWhere('b.state = :state')
            ->setParameter('state', DossierBuildState::Checking->value)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
