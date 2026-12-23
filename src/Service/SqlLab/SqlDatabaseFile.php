<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

use App\Entity\Dossier\Dossier;

/**
 * The SQLite file of a dossier (step 5.6, conception § 7): the teaching schema created with its
 * comments, then SqlProjection's rows - written by pdo_sqlite in a temporary file that the caller
 * sends and deletes. It is what the browser queries with sql.js and what a student downloads, « la
 * base de données accompagnant le PGI ». The server runs on it only a teacher's query: the answer
 * key of a mission's query (run()), never a student's.
 *
 * @phpstan-import-type Row from SqlProjection
 */
final readonly class SqlDatabaseFile
{
    /** What a query run here may return at most: a reference query answering more is refused. */
    public const int MAX_ROWS = SqlResult::MAX_ROWS;

    public function __construct(private SqlProjection $projection)
    {
    }

    /**
     * A new temporary file holding the dossier's base: the caller deletes it. The tables `withheld`
     * are created empty: what the viewer's profile does not read (review 5.8, SqlLabController).
     *
     * @param list<string> $withheld table names
     */
    public function write(Dossier $dossier, array $withheld = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'peyra-sql-');
        if (false === $path) {
            throw new \RuntimeException('No temporary file for the SQL base.');
        }
        try {
            $rows = $this->projection->rows($dossier);
            foreach ($withheld as $table) {
                $rows[$table] = [];
            }
            self::fill($path, $rows);
        } catch (\Throwable $error) {
            @unlink($path);
            throw $error;
        }

        return $path;
    }

    /**
     * The rows written into a fresh base at that path. The tables `absent` do not exist in it, and no key names
     * them (« Emporter le dossier », step 6.4a).
     *
     * @param array<string, list<Row>> $rows   by table
     * @param list<string>             $absent table names
     */
    public static function fill(string $path, array $rows, array $absent = []): void
    {
        $pdo = new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA journal_mode = OFF');
        $pdo->beginTransaction();
        foreach (TeachingSchema::tables() as $table) {
            if (\in_array($table->name, $absent, true)) {
                continue;
            }
            $pdo->exec($table->ddl($absent));
            $names = $table->columnNames();
            $insert = $pdo->prepare(\sprintf('INSERT INTO %s (%s) VALUES (%s)', $table->name, implode(', ', $names), implode(', ', array_fill(0, \count($names), '?'))));
            foreach ($rows[$table->name] ?? [] as $row) {
                foreach ($names as $i => $name) {
                    if (!\array_key_exists($name, $row)) {
                        throw new \LogicException(\sprintf('The projection gives no « %s.%s ».', $table->name, $name));
                    }
                    $value = $row[$name];
                    $insert->bindValue($i + 1, $value, match (true) {
                        null === $value => \PDO::PARAM_NULL,
                        \is_int($value) => \PDO::PARAM_INT,
                        default => \PDO::PARAM_STR,
                    });
                }
                $insert->execute();
            }
        }
        $pdo->commit();
    }

    /**
     * A teacher's query run read-only on a base: its columns and its rows, each value as a text (or
     * null) - the PDO driver is asked for texts, so no number is ever a float here.
     *
     * @throws SqlQueryFailed when the base refuses it, or it answers more than MAX_ROWS rows
     */
    public static function run(string $path, string $sql): SqlResult
    {
        try {
            $pdo = new \PDO('sqlite:'.$path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_STRINGIFY_FETCHES => true,
                \Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY,
            ]);
            $pdo->exec('PRAGMA query_only = ON');
            $statement = $pdo->query($sql);
            if (false === $statement) {
                throw new SqlQueryFailed('La requête ne s’exécute pas.');
            }
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); ++$i) {
                $meta = $statement->getColumnMeta($i);
                $columns[] = false === $meta ? 'colonne_'.($i + 1) : $meta['name'];
            }
            $rows = [];
            while (false !== ($row = $statement->fetch(\PDO::FETCH_NUM))) {
                if (\count($rows) >= self::MAX_ROWS) {
                    throw new SqlQueryFailed(\sprintf('La requête rend plus de %d lignes.', self::MAX_ROWS));
                }
                $rows[] = array_map(static fn (mixed $value): ?string => null === $value ? null : (\is_scalar($value) ? (string) $value : ''), $row);
            }

            return new SqlResult($columns, $rows);
        } catch (\PDOException $error) {
            throw new SqlQueryFailed('SQLite refuse la requête : '.$error->getMessage(), previous: $error);
        }
    }
}
