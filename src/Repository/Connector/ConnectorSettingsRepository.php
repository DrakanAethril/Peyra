<?php

declare(strict_types=1);

namespace App\Repository\Connector;

use App\Entity\Connector\ConnectorSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ConnectorSettings> */
final class ConnectorSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConnectorSettings::class);
    }

    /** The one row, or null before an administrator first changed the setting. */
    public function findCurrent(): ?ConnectorSettings
    {
        return $this->findOneBy([], ['id' => 'ASC']);
    }
}
