<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Entity\Mission\MissionProgress;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The mission each card of « Mes dossiers » draws, for every dossier a student holds in three queries,
 * whatever their number: the givings of the distributions that made them, then their progress. A
 * dossier plays the latest mission given to its distribution - CurrentMission's reading, done for a
 * whole list - and its rank is counted as MissionAssignmentRepository::rankOf() counts it
 * (DossierMissionCardsTest holds both equal), a dossier not yet prepared for a mission playing the one before. A dossier no distribution made has no card.
 */
final readonly class DossierMissionCards
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<Dossier> $dossiers
     *
     * @return array<int, DossierMissionCard> by dossier id
     */
    public function of(array $dossiers, \DateTimeImmutable $now): array
    {
        $ids = array_values(array_filter(array_map(static fn (Dossier $dossier): ?int => $dossier->isTemplate() ? null : $dossier->getId(), $dossiers)));
        if ([] === $ids) {
            return [];
        }

        /** @var list<array{0: MissionAssignment, dossierId: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('a', 'm', 'IDENTITY(c.dossier) AS dossierId')
            ->from(MissionAssignment::class, 'a')
            ->join('a.mission', 'm')
            ->join(DistributionCopy::class, 'c', 'WITH', 'c.distribution = a.distribution')
            ->andWhere('c.dossier IN (:dossiers)')->setParameter('dossiers', $ids)
            ->orderBy('a.givenAt', 'DESC')->addOrderBy('a.id', 'DESC')
            ->getQuery()->getResult();

        /** @var array<int, MissionAssignment> $current the latest giving per dossier */
        $current = [];
        /** @var array<int, array<int, MissionAssignment>> $byDistribution every giving of a distribution, by id */
        $byDistribution = [];
        $unready = [];
        foreach ($this->entityManager->getRepository(MissionPreparation::class)->findUnreadyByDossier($ids) as $dossierId => $preparations) {
            foreach ($preparations as $preparation) {
                $unready[$dossierId][(int) $preparation->getAssignment()->getId()] = true;
            }
        }
        foreach ($rows as $row) {
            $assignment = $row[0];
            if (!isset($unready[(int) $row['dossierId']][(int) $assignment->getId()])) {
                $current[(int) $row['dossierId']] ??= $assignment;
            }
            $byDistribution[(int) $assignment->getDistribution()->getId()][(int) $assignment->getId()] = $assignment;
        }
        if ([] === $current) {
            return [];
        }

        $progress = [];
        /** @var list<MissionProgress> $found */
        $found = $this->entityManager->getRepository(MissionProgress::class)->findBy(['assignment' => array_values($current), 'dossier' => array_keys($current)]);
        foreach ($found as $row) {
            $progress[$row->getAssignment()->getId().'-'.$row->getDossier()->getId()] = $row;
        }

        $cards = [];
        foreach ($current as $dossierId => $assignment) {
            $submittedAt = ($progress[$assignment->getId().'-'.$dossierId] ?? null)?->getSubmittedAt();
            $cards[$dossierId] = new DossierMissionCard(
                $assignment,
                self::rank($assignment, $byDistribution[(int) $assignment->getDistribution()->getId()]),
                $submittedAt,
                null === $submittedAt && $assignment->getDueAt() < $now,
            );
        }

        return $cards;
    }

    /**
     * « Mission 3 »: the givings of its distribution up to it, by date then id (rankOf()'s rule).
     *
     * @param array<int, MissionAssignment> $givings
     */
    private static function rank(MissionAssignment $assignment, array $givings): int
    {
        $at = $assignment->getGivenAt();
        $id = (int) $assignment->getId();

        return \count(array_filter($givings, static fn (MissionAssignment $other): bool => $other->getGivenAt() < $at || ($other->getGivenAt() == $at && (int) $other->getId() <= $id)));
    }
}
