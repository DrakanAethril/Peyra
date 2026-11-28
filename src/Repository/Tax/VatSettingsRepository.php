<?php

declare(strict_types=1);

namespace App\Repository\Tax;

use App\Entity\Tax\VatSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<VatSettings> */
final class VatSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VatSettings::class);
    }
}
