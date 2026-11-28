<?php

declare(strict_types=1);

namespace App\Repository\Mission;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionComment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionComment> */
final class MissionCommentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionComment::class);
    }

    /** @return list<MissionComment> the comments left on a dossier for a giving, the newest first */
    public function findFor(MissionAssignment $assignment, Dossier $dossier): array
    {
        return $this->findBy(['assignment' => $assignment, 'dossier' => $dossier], ['postedAt' => 'DESC', 'id' => 'DESC']);
    }

    /** @return array<int, int> the number of comments by dossier id, for a giving */
    public function countByDossier(MissionAssignment $assignment): array
    {
        /** @var list<array{dossier: int|string, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('IDENTITY(c.dossier) AS dossier', 'COUNT(c.id) AS total')
            ->andWhere('c.assignment = :assignment')->setParameter('assignment', $assignment)
            ->groupBy('c.dossier')
            ->getQuery()->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['dossier']] = (int) $row['total'];
        }

        return $counts;
    }
}
