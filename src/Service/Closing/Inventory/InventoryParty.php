<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

/**
 * A third party as an inventory cycle writes it (step 3.5): on its own account, the grid's Compte cell
 * takes its auxiliary code (or its account's number, the Tiers cell then naming it); on another
 * collective account of its nature (416, 4098, 4198) the Tiers cell takes its auxiliary code or code.
 */
final readonly class InventoryParty
{
    public function __construct(
        public string $code,
        public string $name,
        public ?string $account,
        public ?string $auxiliary,
        public bool $customer,
        public bool $supplier,
    ) {
    }

    /** @return array{0: string, 1: string} the Compte and Tiers cells of a line on its own account */
    public function ownCells(): array
    {
        return null !== $this->auxiliary && null !== $this->account ? [$this->auxiliary, ''] : [(string) $this->account, $this->code];
    }

    /** What names it in the Tiers cell of another account. */
    public function reference(): string
    {
        return $this->auxiliary ?? $this->code;
    }
}
