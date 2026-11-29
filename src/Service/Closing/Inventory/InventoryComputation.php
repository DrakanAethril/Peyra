<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Accounting\Entry\GridLine;

/**
 * What an inventory cycle's assistant works out from its hypotheses (step 3.5): the tables that show
 * the calculation, the entry's lines in the grid's own shape (the entry is made of them by
 * InventoryWorks: one label, the general journal, the exercise's last day), and notes.
 */
final readonly class InventoryComputation
{
    /**
     * @param list<InventoryTable> $tables
     * @param list<GridLine>       $lines
     * @param list<string>         $notes
     */
    public function __construct(
        public array $tables,
        public array $lines,
        public array $notes = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->lines;
    }
}
