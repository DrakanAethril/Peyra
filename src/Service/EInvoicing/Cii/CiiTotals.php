<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

use App\Service\Shared\Money;

/**
 * The document's totals (BG-22): the sum of the lines (BT-106), of the document's allowances and
 * charges (BT-107, BT-108), the total excluding tax (BT-109), the VAT (BT-110), the total including
 * tax (BT-112), the amount already paid (BT-113) and the amount due (BT-115). Null is absent: a read
 * XML may lack one, which CiiRules names.
 */
final readonly class CiiTotals
{
    public function __construct(
        public ?Money $lineTotal,
        public ?Money $allowanceTotal,
        public ?Money $chargeTotal,
        public ?Money $taxBasisTotal,
        public ?Money $taxTotal,
        public ?Money $grandTotal,
        public ?Money $prepaid,
        public ?Money $duePayable,
    ) {
    }
}
