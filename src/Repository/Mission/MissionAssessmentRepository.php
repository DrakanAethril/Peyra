<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionAssessment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionAssessment> */
final class MissionAssessmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionAssessment::class);
    }

    public function findOneFor(MissionAssignment $assignment, Dossier $dossier): ?MissionAssessment
    {
        return $this->findOneBy(['assignment' => $assignment, 'dossier' => $dossier]);
    }

    /** @return array<int, MissionAssessment> by dossier id */
    public function findByAssignment(MissionAssignment $assignment): array
    {
        $byDossier = [];
        foreach ($this->findBy(['assignment' => $assignment]) as $assessment) {
            $byDossier[(int) $assessment->getDossier()->getId()] = $assessment;
        }

        return $byDossier;
    }
}
