<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionStart;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionStart> */
final class MissionStartRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionStart::class);
    }

    public function findOneFor(MissionAssignment $assignment, Dossier $dossier): ?MissionStart
    {
        return $this->findOneBy(['assignment' => $assignment, 'dossier' => $dossier]);
    }
}
