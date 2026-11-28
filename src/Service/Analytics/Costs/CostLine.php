<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A line of a cost table (lot 5, step 5.2): a stable id (the cell a student fills at « Aucun
 * filet »), its label, the quantity and the unit cost when it has them, the amount, and its
 * calculation or its source written out.
 */
final readonly class CostLine
{
    public function __construct(
        public string $id,
        public string $label,
        public ?BigDecimal $quantity,
        public ?Money $unit,
        public Money $amount,
        public string $formula,
        public bool $total = false,
    ) {
    }
}
