<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

/**
 * A column of an inventory cycle's hypotheses (step 3.5): its key in the stored line, its French
 * header, its type, whether a line must fill it, and for a choice its options ({value, label}, the
 * first one the default).
 */
final readonly class InventoryField
{
    /** @param list<array{value: string, label: string}> $options */
    public function __construct(
        public string $key,
        public string $label,
        public InventoryFieldType $type,
        public bool $required = false,
        public array $options = [],
    ) {
    }

    /** What an empty line holds in this column. */
    public function blank(): string|int|bool
    {
        return match ($this->type) {
            InventoryFieldType::Amount, InventoryFieldType::Hundredths, InventoryFieldType::Count => 0,
            InventoryFieldType::Flag => false,
            InventoryFieldType::Choice => $this->options[0]['value'] ?? '',
            default => '',
        };
    }

    /** Whether the column is a figure: right-aligned. */
    public function isNumeric(): bool
    {
        return \in_array($this->type, [InventoryFieldType::Amount, InventoryFieldType::Hundredths, InventoryFieldType::Count, InventoryFieldType::Decimal], true);
    }
}
