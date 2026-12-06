<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A line of the invoice (BG-25): its identifier (BT-126), the seller's article code (BT-155), the
 * item's name (BT-153), its net price (BT-146), the quantity and its unit (BT-129, BT-130), its VAT
 * category and rate (BT-151, BT-152), its allowances and charges (BG-27, BG-28) and its net amount
 * (BT-131).
 */
final readonly class CiiLine
{
    /** @param list<CiiAllowanceCharge> $allowances */
    public function __construct(
        public string $id,
        public ?string $articleCode,
        public string $name,
        public Money $netPrice,
        public BigDecimal $quantity,
        public string $unitCode,
        public string $category,
        public ?BigDecimal $rate,
        public array $allowances,
        public Money $total,
    ) {
    }
}
