<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Enum\Closing\InventoryWorkState;

/**
 * One line of the inventory dashboard (step 3.5): a cycle - or the dotations of the fixed assets,
 * whose screen is step 3.4's -, its pièce, where it stands, the amount of its entry when the assistant
 * computes one, and the screen that opens it.
 */
final readonly class InventoryBoardRow
{
    public function __construct(
        public string $label,
        public string $description,
        public string $document,
        public InventoryWorkState $state,
        public ?int $amount,
        public string $route,
        public ?string $kind,
    ) {
    }
}
