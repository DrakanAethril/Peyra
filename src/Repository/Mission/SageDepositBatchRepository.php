<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDepositBatch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SageDepositBatch> */
final class SageDepositBatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SageDepositBatch::class);
    }

    public function findOneFor(MissionAssignment $assignment, User $by): ?SageDepositBatch
    {
        return $this->findOneBy(['assignment' => $assignment, 'createdBy' => $by]);
    }
}
