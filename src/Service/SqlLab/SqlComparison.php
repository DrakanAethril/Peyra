<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * A student's result against the answer key's (SqlResultComparator): the verdict and its figures -
 * columns and rows on each side, expected rows the student's result lacks, rows it has in excess.
 */
final readonly class SqlComparison
{
    public function __construct(
        public SqlVerdict $verdict,
        public int $expectedColumns,
        public int $submittedColumns,
        public int $expectedRows,
        public int $submittedRows,
        public int $missingRows = 0,
        public int $extraRows = 0,
    ) {
    }

    /** The verdict in words, for the teacher's correction. */
    public function sentence(): string
    {
        return match ($this->verdict) {
            SqlVerdict::Same => 'Même résultat que la requête du corrigé.',
            SqlVerdict::Columns => \sprintf('%d colonne%s au lieu de %d.', $this->submittedColumns, $this->submittedColumns > 1 ? 's' : '', $this->expectedColumns),
            SqlVerdict::RowCount => \sprintf('%d ligne%s au lieu de %d.', $this->submittedRows, $this->submittedRows > 1 ? 's' : '', $this->expectedRows),
            SqlVerdict::Rows => \sprintf('Autant de lignes, mais %d ligne%s attendue%s manque%s.', $this->missingRows, $this->missingRows > 1 ? 's' : '', $this->missingRows > 1 ? 's' : '', $this->missingRows > 1 ? 'nt' : ''),
            SqlVerdict::Order => 'Les bonnes lignes, dans un autre ordre que celui demandé.',
        };
    }
}
