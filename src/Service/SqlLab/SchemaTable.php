<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * A table of the teaching schema (TeachingSchema): its name, its comment, its columns and its place
 * in the diagram (a column and a rank of the grid).
 */
final readonly class SchemaTable
{
    /** @param list<SchemaColumn> $columns */
    public function __construct(
        public string $name,
        public string $comment,
        public array $columns,
        public int $gridColumn,
        public int $gridRank,
    ) {
    }

    /** @return list<string> */
    public function columnNames(): array
    {
        return array_map(static fn (SchemaColumn $column): string => $column->name, $this->columns);
    }

    /**
     * The CREATE TABLE statement, each column followed by its comment: SQLite keeps the statement
     * as written in `sqlite_master`, so the downloaded base carries its own documentation.
     *
     * @param list<string> $absent the tables the base does not have: no key names them
     */
    public function ddl(array $absent = []): string
    {
        $lines = ['CREATE TABLE '.$this->name.' ( -- '.$this->comment];
        $last = \count($this->columns) - 1;
        foreach ($this->columns as $i => $column) {
            $lines[] = '    '.$column->ddl($absent).($i < $last ? ',' : '').' -- '.$column->comment;
        }
        $lines[] = ')';

        return implode("\n", $lines);
    }
}
