<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * An allowance or a charge, on a line (BG-27, BG-28) or on the document (BG-20, BG-21): its amount,
 * the base and the percentage it was computed on, its reason (code and text) and - on the document
 * only - the VAT category and rate it falls under.
 */
final readonly class CiiAllowanceCharge
{
    public function __construct(
        public bool $charge,
        public Money $amount,
        public ?Money $base = null,
        public ?BigDecimal $percent = null,
        public ?string $reasonCode = null,
        public ?string $reason = null,
        public ?string $category = null,
        public ?BigDecimal $rate = null,
    ) {
    }
}
