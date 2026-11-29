<?php

declare(strict_types=1);

namespace App\Repository\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Tax\CorporateTaxReturn;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<CorporateTaxReturn>
 */
final class CorporateTaxReturnRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CorporateTaxReturn::class);
    }

    public function findOne(Dossier $dossier, Exercise $exercise): ?CorporateTaxReturn
    {
        return $this->findOneBy(['dossier' => $dossier, 'exercise' => $exercise]);
    }
}
