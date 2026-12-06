<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\EInvoicing\EReportingPreparation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<EReportingPreparation>
 */
final class EReportingPreparationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EReportingPreparation::class);
    }
}
