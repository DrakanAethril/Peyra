<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Service\Shared\Money;

/**
 * A fixed asset disposed of in the exercise, as the 2059-A reads it (step 3.7c): its code (the line's
 * key), what the line says of it (nature and date of acquisition), its account, its cost, the
 * depreciation practised up to its way out - the books' and the dérogatoire still standing, both
 * deducted for tax - and its price.
 */
final readonly class LiasseDisposal
{
    public function __construct(
        public string $code,
        public string $label,
        public string $account,
        public Money $cost,
        public Money $depreciation,
        public Money $price,
    ) {
    }
}
