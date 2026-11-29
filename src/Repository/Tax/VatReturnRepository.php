<?php

declare(strict_types=1);

namespace App\Repository\Tax;

use App\Entity\Tax\VatReturn;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<VatReturn> */
final class VatReturnRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VatReturn::class);
    }
}
