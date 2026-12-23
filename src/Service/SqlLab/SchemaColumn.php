<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * A column of the teaching schema (TeachingSchema): its name, its declared type, its comment, and
 * whether it is the table's key or which « table.colonne » it refers to.
 */
final readonly class SchemaColumn
{
    public function __construct(
        public string $name,
        public string $type,
        public string $comment,
        public bool $primary = false,
        public ?string $references = null,
    ) {
    }

    /** The type in words, as the schema beside the editor says it. */
    public function typeLabel(): string
    {
        return match (true) {
            str_starts_with($this->type, 'INTEGER') => 'entier',
            str_starts_with($this->type, 'VARCHAR') => 'texte',
            str_starts_with($this->type, 'DECIMAL') => 'décimal',
            'DATE' === $this->type => 'date',
            'BOOLEAN' === $this->type => 'booléen (0 ou 1)',
            default => strtolower($this->type),
        };
    }

    /** The table it refers to, null when it refers to none. */
    public function referencedTable(): ?string
    {
        return null === $this->references ? null : explode('.', $this->references)[0];
    }

    /** @param list<string> $absent the tables the base does not have: no key names them */
    public function ddl(array $absent = []): string
    {
        $sql = $this->name.' '.$this->type;
        if ($this->primary) {
            $sql .= ' PRIMARY KEY';
        } elseif (null !== $this->references && !\in_array($this->referencedTable(), $absent, true)) {
            [$table, $column] = explode('.', $this->references);
            $sql .= ' REFERENCES '.$table.'('.$column.')';
        }

        return $sql;
    }
}
