<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryField;
use App\Service\Closing\Inventory\InventoryRows;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The assistant of one inventory cycle (step 3.5), pure over its context: the columns of its
 * hypotheses, what is wrong with a line besides an empty required column (by line index and key),
 * and what the lines come to - the tables of the calculation and the entry's lines. It writes nothing:
 * InventoryWorks keeps the hypotheses and hands the entry to AccountingGateway.
 *
 * @phpstan-import-type Line from InventoryRows
 */
#[AutoconfigureTag('app.inventory_assistant')]
interface InventoryAssistant
{
    public function kind(): InventoryWorkKind;

    /** How the assistant reads its lines, one paragraph above the form. */
    public function explanation(): string;

    /** @return list<InventoryField> */
    public function fields(InventoryContext $context): array;

    /**
     * @param list<Line> $lines
     *
     * @return array<int, array<string, string>>
     */
    public function check(InventoryContext $context, array $lines): array;

    /** @param list<Line> $lines */
    public function compute(InventoryContext $context, array $lines): InventoryComputation;
}
