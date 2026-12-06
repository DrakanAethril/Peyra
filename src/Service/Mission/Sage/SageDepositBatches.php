<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDepositBatch;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\SageDepositBatchRepository;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierHolders;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The class batch of Sage exports (lot 8, step 8.6; conception § 15): several files sent at once from
 * the mission's follow-up, each read (SageFecReading) and given the student SageDepositBatchRules
 * guesses, kept as a batch until the teacher confirms - then each accepted line is deposited through
 * SageDeposits::receive(), the one door - or abandons it. A new batch replaces the one not confirmed.
 *
 * @phpstan-import-type BatchFile from SageDepositBatch
 */
final readonly class SageDepositBatches
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SageDepositBatchRepository $batches,
        private DistributionCopyRepository $copies,
        private DossierHolders $holders,
        private SageDeposits $deposits,
    ) {
    }

    /**
     * The batch of these files, replacing the teacher's unconfirmed one on the mission.
     *
     * @param list<array{name: string, bytes: ?string, refusal: ?string}> $files `bytes` null when the file never reached the reading, `refusal` then says why
     */
    public function create(MissionAssignment $assignment, User $by, array $files, \DateTimeImmutable $now): SageDepositBatch
    {
        $candidates = $this->candidates($assignment);
        $rows = [];
        foreach ($files as $file) {
            $entries = null;
            $refusal = $file['refusal'];
            $bytes = $file['bytes'] ?? '';
            if (null === $refusal) {
                $read = SageFecReading::read($bytes, $file['name']);
                if ($read instanceof SageFecRefusal) {
                    $refusal = $read->message;
                } else {
                    $entries = \count($read->entries);
                }
            }
            $rows[] = [
                'name' => mb_substr($file['name'], 0, 255),
                'payload' => base64_encode((string) gzencode(null === $refusal ? $bytes : '', 6)),
                'entries' => $entries,
                'refusal' => $refusal,
                'guess' => null === $refusal ? SageDepositBatchRules::guess($file['name'], $candidates) : null,
            ];
        }
        $previous = $this->batches->findOneFor($assignment, $by);
        if (null !== $previous) {
            $this->entityManager->remove($previous);
            $this->entityManager->flush();
        }
        $batch = new SageDepositBatch($assignment, $by, $now, $rows);
        $this->entityManager->persist($batch);
        $this->entityManager->flush();

        return $batch;
    }

    /**
     * The copies the batch can be deposited for: each with the name of its holder, the distribution's
     * order of asking.
     *
     * @return list<array{copy: Dossier, holder: string}>
     */
    public function copiesOf(MissionAssignment $assignment): array
    {
        $out = [];
        foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
            $dossier = $copy->getDossier();
            if (null !== $dossier) {
                $out[] = ['copy' => $dossier, 'holder' => Distributions::holderOf($copy)];
            }
        }

        return $out;
    }

    /**
     * The copy chosen by more than one line: line index => copy id, for the lines the choice is shared on.
     *
     * @param array<int, int> $choices line index => copy id
     *
     * @return list<int> the copy ids chosen twice or more
     */
    public static function duplicates(array $choices): array
    {
        return array_keys(array_filter(array_count_values($choices), static fn (int $count): bool => $count > 1));
    }

    /**
     * Deposits every line read and given a copy; the batch is deleted. A copy the teacher may not
     * deposit for ($allowed) is left like a line without a student.
     *
     * @param array<int, int>         $choices line index => copy id (a line absent has no student)
     * @param callable(Dossier): bool $allowed
     */
    public function confirm(SageDepositBatch $batch, array $choices, callable $allowed, User $by, \DateTimeImmutable $now): SageBatchOutcome
    {
        $assignment = $batch->getAssignment();
        $byId = [];
        foreach ($this->copiesOf($assignment) as $one) {
            $byId[(int) $one['copy']->getId()] = $one['copy'];
        }
        $deposited = [];
        $refused = [];
        $unassigned = [];
        foreach ($batch->getFiles() as $index => $file) {
            if (null !== $file['refusal']) {
                $refused[] = ['name' => $file['name'], 'reason' => $file['refusal']];
                continue;
            }
            $copy = isset($choices[$index]) ? ($byId[$choices[$index]] ?? null) : null;
            if (null === $copy || !$allowed($copy)) {
                $unassigned[] = $file['name'];
                continue;
            }
            $result = $this->deposits->receive($assignment, $copy, $batch->bytesOf($index), $file['name'], $by, $now);
            if ($result instanceof SageFecRefusal) {
                $refused[] = ['name' => $file['name'], 'reason' => $result->message];
            } else {
                $deposited[] = $file['name'];
            }
        }
        $this->abandon($batch);

        return new SageBatchOutcome($deposited, $refused, $unassigned);
    }

    public function abandon(SageDepositBatch $batch): void
    {
        $this->entityManager->remove($batch);
        $this->entityManager->flush();
    }

    /** @return list<SageBatchCandidate> */
    private function candidates(MissionAssignment $assignment): array
    {
        $out = [];
        foreach ($this->copiesOf($assignment) as $one) {
            foreach ($this->holders->of($one['copy']) as $member) {
                $out[] = new SageBatchCandidate((int) $one['copy']->getId(), $member->getLogin(), $member->getDisplayName(), $member->getSortName());
            }
        }

        return $out;
    }
}
