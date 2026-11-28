<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * A line of a table of the annexe: the provisions (opening, increases, decreases, closing) or the
 * receivables and debts by term (total, at one year at most, at more than one year) - `figures` in
 * the order of the table's columns.
 */
final readonly class TableRow
{
    /** @param list<Money> $figures */
    public function __construct(
        public string $label,
        public array $figures,
    ) {
    }

    /** @param list<self> $rows */
    public static function total(string $label, array $rows, int $columns): self
    {
        $figures = [];
        for ($i = 0; $i < $columns; ++$i) {
            $figures[] = Money::sum(array_map(static fn (self $row): Money => $row->figures[$i] ?? Money::zero(), $rows));
        }

        return new self($label, $figures);
    }
}
