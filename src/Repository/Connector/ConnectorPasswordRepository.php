<?php

declare(strict_types=1);

namespace App\Repository\Connector;

use App\Entity\Connector\ConnectorPassword;
use App\Entity\Identity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ConnectorPassword> */
final class ConnectorPasswordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConnectorPassword::class);
    }

    public function findOneFor(User $user): ?ConnectorPassword
    {
        return $this->findOneBy(['user' => $user]);
    }
}
