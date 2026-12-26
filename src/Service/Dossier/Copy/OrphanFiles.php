<?php

declare(strict_types=1);

namespace App\Service\Dossier\Copy;

use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseError;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;

/**
 * The files left under the number of a dossier that is not in the base (step 15.2): a copy killed while it wrote - its rows
 * were rolled back, its files not -, a file sent to a dossier at the instant it was deleted. Swept once a day
 * (app:storage:sweep). It only finishes late what DossierEraser does at once when a dossier goes.
 *
 * A file kept for nothing is harmless, a student's file lost is not: everything here errs on the side of keeping. A file goes
 * only when all of this holds:
 * - it lies under `dossiers/<number>/`, and no dossier bears that number - a file no row names in a dossier that exists stays;
 * - the number is below the highest one in the base, so it was given and will not be again (a base just created, or put back to
 *   an older day, knows nothing of the numbers above);
 * - no transaction still open is making that dossier: the row is asked with a lock, and one somebody holds stays;
 * - every file of the number is older than GRACE_DAYS - the age the storage gives, unknown counting as recent. The longest
 *   transaction of Peyra lasts minutes;
 * - the base is the one of this storage: it names a file that is there, by a key drawn at random. A base pointed at another
 *   one's bucket deletes nothing.
 * Files are deleted one by one, as they were listed: what arrives meanwhile stays.
 */
final readonly class OrphanFiles
{
    public const int GRACE_DAYS = 30;

    /** How many files a run deletes at most; the next day's takes up the rest. */
    public const int FILES = 500;

    /** Among how many of the last files the base names one must be in the storage. */
    private const int WITNESSES = 20;

    public function __construct(private DossierFiles $files, private Connection $connection, private LoggerInterface $logger)
    {
    }

    /**
     * @param bool $dryRun says what would go, and deletes nothing
     *
     * @return array<int, array{files: int, from: \DateTimeImmutable, to: \DateTimeImmutable}> by dossier's number: how many files went, and when they were written
     */
    public function sweep(\DateTimeImmutable $now, bool $dryRun = false): array
    {
        // The storage first, the base after: a dossier made in between is seen.
        $numbers = $this->files->dossiers();
        $last = $this->connection->fetchOne('SELECT MAX(id) FROM dossier');
        $below = array_values(array_filter($numbers, static fn (int $id): bool => is_numeric($last) && $id < (int) $last));
        $gone = array_values(array_diff($below, array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn('SELECT id FROM dossier WHERE id IN (?)', [$below], [ArrayParameterType::INTEGER]))));
        if ([] === $gone) {
            return [];
        }
        if (!$this->isTheBaseOfThisStorage()) {
            $this->logger->error('Le stockage contient des fichiers de dossiers absents de la base, mais aucun des derniers fichiers que la base connaît : rien n’est supprimé. Vérifiez que cette base et ce stockage vont ensemble.', ['dossiers' => \count($gone)]);

            return [];
        }
        $before = $now->modify(\sprintf('-%d days', self::GRACE_DAYS))->getTimestamp();
        $swept = [];
        $left = self::FILES;
        foreach ($gone as $id) {
            $dates = $this->files->dates($id);
            $known = array_filter($dates, is_int(...));
            if ([] === $dates || \count($known) < \count($dates) || max($known) >= $before || $this->isBeingMade($id)) {
                continue;
            }
            $keys = \array_slice(array_keys($dates), 0, $left);
            if (!$dryRun) {
                $this->files->deleteKeys($id, $keys);
            }
            $swept[$id] = ['files' => \count($keys), 'from' => $now->setTimestamp(min($known)), 'to' => $now->setTimestamp(max($known))];
            $left -= \count($keys);
            if ($left <= 0) {
                break;
            }
        }

        return $swept;
    }

    /** Whether the row exists after all, or a transaction not over yet holds it; not waited for. */
    private function isBeingMade(int $id): bool
    {
        try {
            return false !== $this->connection->fetchOne('SELECT id FROM dossier WHERE id = ? LOCK IN SHARE MODE NOWAIT', [$id], [ParameterType::INTEGER]);
        } catch (DatabaseError) {
            return true;
        }
    }

    /** Every dossier's, read around the filter: only the keys, to know whether the files are there. */
    private function isTheBaseOfThisStorage(): bool
    {
        foreach ($this->connection->fetchAllAssociative('SELECT dossier_id, file_key FROM document ORDER BY id DESC LIMIT '.self::WITNESSES) as $row) {
            if (is_numeric($row['dossier_id']) && \is_string($row['file_key']) && $this->files->exists((int) $row['dossier_id'], $row['file_key'])) {
                return true;
            }
        }

        return false;
    }
}
