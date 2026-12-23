<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Every row of the base, table by table, before and after a release task (steps 9B.P, 12.4): what production held keeps
 * every value, whatever the task adds.
 */
trait FingerprintsRows
{
    /** @return array<string, array<int|string, string>> by table, each row's fingerprint by its id */
    private function rows(): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $rows = [];
        foreach ($connection->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id' ORDER BY TABLE_NAME") as $table) {
            if (!\is_string($table)) {
                continue;
            }
            $rows[$table] = [];
            foreach ($connection->iterateAssociative('SELECT * FROM `'.$table.'`') as $row) {
                $id = $row['id'];
                $rows[$table][\is_int($id) || \is_string($id) ? $id : 0] = hash('xxh128', serialize($row));
            }
        }
        self::assertArrayHasKey('dossier', $rows);

        return $rows;
    }

    /**
     * The rows of `$before` changed or gone since, as « table#id ».
     *
     * @param array<string, array<int|string, string>> $before
     *
     * @return list<string>
     */
    private function changedSince(array $before): array
    {
        $changed = [];
        $after = $this->rows();
        foreach ($before as $table => $rows) {
            foreach (array_keys(array_diff_assoc($rows, $after[$table] ?? [])) as $id) {
                $changed[] = $table.'#'.$id;
            }
        }

        return $changed;
    }
}
