<?php

declare(strict_types=1);

namespace App\Repository\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\TakeAway;
use App\Entity\Identity\User;
use App\Enum\Dossier\TakeAwayState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The archives of « Emporter le dossier » (step 6.4a). What the background work writes goes through one UPDATE
 * guarded by the asking's token: it answers false when that asking is no more (asked again, dossier deleted).
 *
 * @extends ServiceEntityRepository<TakeAway>
 */
final class TakeAwayRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TakeAway::class);
    }

    public function findOneOf(Dossier $dossier, User $person): ?TakeAway
    {
        return $this->findOneBy(['dossier' => $dossier, 'person' => $person]);
    }

    public function hasPending(): bool
    {
        return [] !== $this->findPendingIds(1);
    }

    /** @return list<int> the askings to serve, the oldest first */
    public function findPendingIds(?int $limit = null): array
    {
        $query = $this->createQueryBuilder('t')->select('t.id')
            ->where('t.state IN (:states)')->setParameter('states', [TakeAwayState::Waiting, TakeAwayState::Preparing])
            ->orderBy('t.requestedAt', 'ASC')->addOrderBy('t.id', 'ASC')->setMaxResults($limit)->getQuery();

        return array_map(intval(...), $query->getSingleColumnResult());
    }

    /** How many askings are served before this one. */
    public function countBefore(TakeAway $takeAway): int
    {
        return (int) $this->createQueryBuilder('t')->select('COUNT(t.id)')
            ->where('t.state IN (:states)')->setParameter('states', [TakeAwayState::Waiting, TakeAwayState::Preparing])
            ->andWhere('t.requestedAt < :at OR (t.requestedAt = :at AND t.id < :id)')
            ->setParameter('at', $takeAway->getRequestedAt(), Types::DATETIME_IMMUTABLE)->setParameter('id', $takeAway->getId())
            ->getQuery()->getSingleScalarResult();
    }

    /** @return list<string> the archives of a dossier that somebody can download */
    public function findKeysOf(int $dossierId): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT file_key FROM dossier_take_away WHERE dossier_id = ? AND file_key IS NOT NULL', [$dossierId]));
    }

    public function start(int $id, string $token, int $attempt): bool
    {
        return $this->write($id, $token, ['state' => TakeAwayState::Preparing->value, 'attempts' => $attempt]);
    }

    public function progress(int $id, string $token, int $done, int $total): bool
    {
        return $this->write($id, $token, ['files_done' => $done, 'files_total' => $total]);
    }

    public function fail(int $id, string $token, string $reason): bool
    {
        return $this->write($id, $token, ['state' => TakeAwayState::Failed->value, 'failure' => mb_substr($reason, 0, 255)]);
    }

    public function finish(int $id, string $token, string $key, int $size, \DateTimeImmutable $readAt, \DateTimeImmutable $dossierDate, \DateTimeImmutable $preparedAt, int $missing): bool
    {
        return $this->write($id, $token, [
            'state' => TakeAwayState::Ready->value, 'file_key' => $key, 'file_size' => $size, 'read_at' => $readAt->format('Y-m-d H:i:s'),
            'dossier_date' => $dossierDate->format('Y-m-d'), 'prepared_at' => $preparedAt->format('Y-m-d H:i:s'), 'missing_files' => $missing, 'failure' => null,
        ]);
    }

    /** Whether the asking is still the one to serve. */
    public function isCurrent(int $id, string $token): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne('SELECT 1 FROM dossier_take_away WHERE id = ? AND token = ?', [$id, $token]);
    }

    /** @param array<string, string|int|null> $values */
    private function write(int $id, string $token, array $values): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('dossier_take_away', $values, ['id' => $id, 'token' => $token]);

        // An UPDATE that changes nothing counts no row: the asking itself is looked up.
        return $this->isCurrent($id, $token);
    }
}
