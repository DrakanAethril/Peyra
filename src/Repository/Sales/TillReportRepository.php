<?php

declare(strict_types=1);

namespace App\Repository\Sales;

use App\Entity\Dossier\Dossier;
use App\Entity\Sales\TillReport;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<TillReport>
 */
final class TillReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TillReport::class);
    }

    /** @return list<TillReport> the days between two, both included, in order */
    public function findBetween(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<TillReport> $reports */
        $reports = $this->createQueryBuilder('r')
            ->andWhere('r.dossier = :dossier')
            ->andWhere('r.day BETWEEN :from AND :to')
            ->setParameter('dossier', $dossier)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('r.day')
            ->addOrderBy('r.number')
            ->getQuery()
            ->getResult();

        return $reports;
    }
}
