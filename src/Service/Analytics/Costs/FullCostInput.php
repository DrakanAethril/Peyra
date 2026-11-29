<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;

/** What a full-cost study calculates from (lot 5, step 5.2): its centres, the primary distribution, the hourly cost of direct labour, its products. */
final readonly class FullCostInput
{
    /**
     * @param list<CostCentre>    $centres
     * @param list<PrimaryCharge> $charges
     * @param list<CostProduct>   $products
     */
    public function __construct(
        public array $centres,
        public array $charges,
        public Money $labourRate,
        public array $products,
    ) {
    }
}
