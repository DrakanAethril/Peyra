<?php

declare(strict_types=1);

namespace App\Service\Dossier\Copy;

use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseError;
use Doctrine\DBAL\ParameterType;

/**
 * The files left under the number of a dossier that is not in the base (step 15.2): a copy killed while it wrote - its rows
 * were rolled back, its files not -, a file sent to a dossier at the instant it was deleted. Listed for the operator
 * (app:storage:sweep), **never deleted** (review 15.R): a dossier missing from the base does not prove that its files are
 * nobody's. A row lost by mistake last night, to be put back from the morning's backup, or another base set on the same
 * storage look exactly the same, however old the files are, and a file kept for nothing harms nobody.
 *
 * Not listed: a dossier being made in a transaction still open, and files less than SETTLED_DAYS old - the age the storage
 * gives, unknown counting as recent.
 */
final readonly class OrphanFiles
{
    public const int SETTLED_DAYS = 30;

    public function __construct(private DossierFiles $files, private Connection $connection)
    {
    }

    /** @return array<int, array{files: int, from: \DateTimeImmutable, to: \DateTimeImmutable}> by dossier's number: how many files, and when they were written */
    public function find(\DateTimeImmutable $now): array
    {
        // The storage first, the base after: a dossier made in between is seen.
        $numbers = $this->files->dossiers();
        $there = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn('SELECT id FROM dossier WHERE id IN (?)', [$numbers], [ArrayParameterType::INTEGER]));
        $before = $now->modify(\sprintf('-%d days', self::SETTLED_DAYS))->getTimestamp();
        $found = [];
        foreach (array_diff($numbers, $there) as $id) {
            $dates = $this->files->dates($id);
            $known = array_filter($dates, is_int(...));
            if ([] === $known || \count($known) < \count($dates) || max($known) >= $before || $this->isBeingMade($id)) {
                continue;
            }
            $found[$id] = ['files' => \count($dates), 'from' => $now->setTimestamp(min($known)), 'to' => $now->setTimestamp(max($known))];
        }

        return $found;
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
}
