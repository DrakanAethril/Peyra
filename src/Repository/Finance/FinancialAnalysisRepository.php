<?php

declare(strict_types=1);

namespace App\Repository\Finance;

use App\Entity\Dossier\Dossier;
use App\Entity\Finance\FinancialAnalysis;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<FinancialAnalysis>
 */
final class FinancialAnalysisRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FinancialAnalysis::class);
    }

    public function findOf(Dossier $dossier): ?FinancialAnalysis
    {
        return $this->findOneBy(['dossier' => $dossier]);
    }
}
