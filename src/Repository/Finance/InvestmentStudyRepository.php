<?php

declare(strict_types=1);

namespace App\Repository\Finance;

use App\Entity\Finance\InvestmentStudy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<InvestmentStudy>
 */
final class InvestmentStudyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InvestmentStudy::class);
    }
}
