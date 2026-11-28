<?php

declare(strict_types=1);

namespace App\Repository\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Tax\VatFiling;
use App\Entity\Tax\VatReturn;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context (across the class's dossiers for the teacher's view).
 *
 * @extends ServiceEntityRepository<VatFiling>
 */
final class VatFilingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VatFiling::class);
    }

    public function findOfReturn(VatReturn $return): ?VatFiling
    {
        return $this->findOneBy(['vatReturn' => $return]);
    }

    /** @return list<VatFiling> the dossier's filings, the latest period first */
    public function findOfDossier(Dossier $dossier): array
    {
        return $this->findOfDossiers([$dossier]);
    }

    /**
     * @param list<Dossier> $dossiers
     *
     * @return list<VatFiling> the latest period first
     */
    public function findOfDossiers(array $dossiers): array
    {
        if ([] === $dossiers) {
            return [];
        }

        /** @var list<VatFiling> */
        return $this->createQueryBuilder('f')
            ->addSelect('r')
            ->join('f.vatReturn', 'r')
            ->andWhere('f.dossier IN (:dossiers)')
            ->setParameter('dossiers', $dossiers)
            ->orderBy('r.periodStart', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countOfDossier(Dossier $dossier): int
    {
        return $this->count(['dossier' => $dossier]);
    }
}
