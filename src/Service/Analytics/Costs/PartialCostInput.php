<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

/**
 * What a partial-cost study is calculated from (lot 5, step 5.2b): its period (the point mort is a
 * day of it), its products, the fixed charges of the period line by line, and the principal centres
 * split into variable and fixed - those with a normal activity get the rational imputation.
 */
final readonly class PartialCostInput
{
    /**
     * @param list<PartialProduct> $products
     * @param list<CostLine>       $fixed
     * @param list<CentreSplit>    $centres
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public array $products,
        public array $fixed,
        public array $centres = [],
    ) {
    }
}
