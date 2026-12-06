<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * One line of the VAT breakdown (BG-23), one per category and rate: its base (BT-116), its VAT
 * (BT-117), its category (BT-118) and rate (BT-119), the exemption's reason and code (BT-120, BT-121)
 * and the code of the date the VAT is due on (BT-8: 5 when the seller opted for VAT on debits).
 */
final readonly class CiiVatBreakdown
{
    public function __construct(
        public Money $base,
        public Money $vat,
        public string $category,
        public ?BigDecimal $rate,
        public ?string $exemptionReason = null,
        public ?string $exemptionCode = null,
        public ?string $dueDateTypeCode = null,
    ) {
    }
}
