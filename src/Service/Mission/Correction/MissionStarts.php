<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionStart;
use App\Enum\Dossier\DistributionCopyState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionStartRepository;
use App\Service\Mission\AnswerKey\AnswerKeyReading;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Départ de mission » (step 2.11b): when a mission is given, each ready dossier of the distribution
 * keeps where it stood - its entries' fingerprints and the pièces it had processed - so that the
 * compared correction reads only what the student added since (a mission that follows another in the
 * same dossier does not find the previous one's entries « en trop »). Two aggregated queries per
 * dossier, never a hydration: a class of thirty dossiers of 250 entries is read in well under a
 * second. A dossier still being copied keeps nothing: it is the template, the answer key's own start.
 *
 */
final readonly class MissionStarts
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private DistributionCopyRepository $copies,
        private MissionStartRepository $starts,
        private EntryRows $rows,
    ) {
    }

    /** Persists the start of every ready dossier of the assignment's distribution (the caller flushes). */
    public function take(MissionAssignment $assignment, \DateTimeImmutable $now): void
    {
        foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
            $dossier = $copy->getDossier();
            if (DistributionCopyState::Ready !== $copy->getState() || null === $dossier) {
                continue;
            }
            $this->entityManager->persist(new MissionStart($assignment, $dossier, $this->entryFingerprints($dossier), $this->handledPieces($dossier), $now));
        }
    }

    public function of(MissionAssignment $assignment, Dossier $dossier): ?MissionStart
    {
        return $this->starts->findOneFor($assignment, $dossier);
    }

    /**
     * The fingerprints of the dossier's entries (EntryRows, AnswerKeyReading::fingerprint()).
     *
     * @return list<string>
     */
    public function entryFingerprints(Dossier $dossier): array
    {
        return array_values(array_map(AnswerKeyReading::fingerprint(...), $this->rows->byId($dossier)));
    }

    /**
     * The pièces already posted or set aside, by their arrival (PieceComparator::arrivalKey()).
     *
     * @return list<string>
     */
    public function handledPieces(Dossier $dossier): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT number, duplicate_of_id FROM document WHERE dossier_id = ? AND state NOT IN ('to_process', 'in_progress') ORDER BY id",
            [$dossier->getId()],
        );

        return array_map(static fn (array $row): string => PieceComparator::arrivalKey(null === $row['number'] ? '' : self::scalar($row['number']), null !== $row['duplicate_of_id']), $rows);
    }

    private static function scalar(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
