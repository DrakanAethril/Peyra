<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Enum\Analytics\CostCentreRole;
use Brick\Math\BigDecimal;

/**
 * A centre of a full-cost study (lot 5, step 5.2): a section of the study's axis, its role, and -
 * an auxiliary - the rates in percent at which its total goes to the other centres (100 % in all),
 * or - a principal - its unit of work and their number over the period (for a rate of costs, the
 * unit is « 100 € de chiffre d'affaires » and the number the base divided by 100).
 */
final readonly class CostCentre
{
    /** @param array<string, BigDecimal> $key auxiliary: by recipient centre, its rate in percent */
    public function __construct(
        public string $code,
        public string $label,
        public CostCentreRole $role,
        public array $key = [],
        public string $unit = '',
        public ?BigDecimal $quantity = null,
    ) {
    }
}
