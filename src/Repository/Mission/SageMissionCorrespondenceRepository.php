<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Mission\Mission;
use App\Entity\Mission\SageMissionCorrespondence;
use App\Service\Mission\Sage\SageDecision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SageMissionCorrespondence> */
final class SageMissionCorrespondenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SageMissionCorrespondence::class);
    }

    /** @return list<SageDecision> what the teacher imposed for the mission, as the rule reads it */
    public function decisionsFor(Mission $mission): array
    {
        return array_map(
            static fn (SageMissionCorrespondence $row): SageDecision => new SageDecision($row->getKind(), $row->getCode(), $row->getTarget()),
            $this->findBy(['mission' => $mission], ['id' => 'ASC']),
        );
    }

    /** @return list<SageMissionCorrespondence> */
    public function findOfMission(Mission $mission): array
    {
        return $this->findBy(['mission' => $mission], ['id' => 'ASC']);
    }
}
