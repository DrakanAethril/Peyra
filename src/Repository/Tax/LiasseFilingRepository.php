<?php

declare(strict_types=1);

namespace App\Repository\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Tax\LiasseFiling;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<LiasseFiling>
 */
final class LiasseFilingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LiasseFiling::class);
    }

    public function findOne(Dossier $dossier, Exercise $exercise): ?LiasseFiling
    {
        return $this->findOneBy(['dossier' => $dossier, 'exercise' => $exercise]);
    }

    /** The dossier's latest filing, whatever the exercise. */
    public function findLatest(Dossier $dossier): ?LiasseFiling
    {
        return $this->findOneBy(['dossier' => $dossier], ['filedOn' => 'DESC', 'id' => 'DESC']);
    }

    /** @return list<LiasseFiling> the dossier's filings, the latest first */
    public function findOfDossier(Dossier $dossier): array
    {
        return array_values($this->findBy(['dossier' => $dossier], ['filedOn' => 'DESC', 'id' => 'DESC']));
    }

    public function countOfDossier(Dossier $dossier): int
    {
        return $this->count(['dossier' => $dossier]);
    }
}
