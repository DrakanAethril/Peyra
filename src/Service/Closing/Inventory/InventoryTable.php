<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Shared\Money;

/**
 * A table an inventory cycle's assistant computes (step 3.5): its title, its columns (a figure column
 * is right-aligned), its rows of cells (a text, an amount, or nothing), its total row, and whether the
 * screen folds it (a loan's amortisation table).
 */
final readonly class InventoryTable
{
    /**
     * @param list<array{label: string, numeric: bool}> $columns
     * @param list<list<string|Money|null>>             $rows
     * @param list<string|Money|null>|null              $total
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $rows,
        public ?array $total = null,
        public bool $folded = false,
    ) {
    }
}
