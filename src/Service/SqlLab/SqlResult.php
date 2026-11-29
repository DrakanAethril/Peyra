<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * What a query answered (step 5.6): its column names and its rows, every value a text or null -
 * the browser sends a number as the text it printed, the server's driver gives texts. What a
 * student saves with their query (« son rendu ») and what the answer key's query gives are this,
 * and SqlResultComparator compares two of them. fromArray() reads one from JSON and bounds it.
 *
 * @phpstan-type ResultArray array{columns: list<string>, rows: list<list<?string>>}
 */
final readonly class SqlResult
{
    public const int MAX_ROWS = 500;
    public const int MAX_COLUMNS = 40;
    public const int MAX_VALUE_LENGTH = 500;

    /**
     * @param list<string>        $columns
     * @param list<list<?string>> $rows
     */
    public function __construct(public array $columns, public array $rows)
    {
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws SqlQueryFailed with the sentence to print
     */
    public static function fromArray(array $data): self
    {
        $columns = $data['columns'] ?? null;
        $rows = $data['rows'] ?? null;
        if (!\is_array($columns) || !\is_array($rows) || !array_is_list($columns) || !array_is_list($rows)) {
            throw new SqlQueryFailed('Le résultat de la requête est illisible.');
        }
        if ([] === $columns || \count($columns) > self::MAX_COLUMNS) {
            throw new SqlQueryFailed(\sprintf('Un résultat s’enregistre avec 1 à %d colonnes.', self::MAX_COLUMNS));
        }
        if (\count($rows) > self::MAX_ROWS) {
            throw new SqlQueryFailed(\sprintf('Le résultat dépasse %d lignes : affinez la requête avant de l’enregistrer.', self::MAX_ROWS));
        }
        $names = [];
        foreach ($columns as $column) {
            if (!\is_string($column) || mb_strlen($column) > 120) {
                throw new SqlQueryFailed('Le nom d’une colonne du résultat est illisible.');
            }
            $names[] = $column;
        }
        $read = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !array_is_list($row) || \count($row) !== \count($names)) {
                throw new SqlQueryFailed('Une ligne du résultat n’a pas autant de valeurs que de colonnes.');
            }
            $values = [];
            foreach ($row as $value) {
                if (null !== $value && (!\is_string($value) || mb_strlen($value) > self::MAX_VALUE_LENGTH)) {
                    throw new SqlQueryFailed(\sprintf('Une valeur du résultat est illisible ou dépasse %d caractères.', self::MAX_VALUE_LENGTH));
                }
                $values[] = $value;
            }
            $read[] = $values;
        }

        return new self($names, $read);
    }

    /** @return ResultArray */
    public function toArray(): array
    {
        return ['columns' => $this->columns, 'rows' => $this->rows];
    }
}
