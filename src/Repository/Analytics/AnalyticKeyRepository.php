<?php

declare(strict_types=1);

namespace App\Repository\Analytics;

use App\Entity\Analytics\AnalyticKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<AnalyticKey>
 */
final class AnalyticKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnalyticKey::class);
    }
}
