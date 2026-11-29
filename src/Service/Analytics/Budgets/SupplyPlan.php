<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A material's supply budget (lot 5, step 5.3): its Wilson model (null when the price or the holding
 * rate is nil), the quantity ordered each time (chosen, else the Wilson quantity), the months and
 * the deliveries - or the sentence of why it is not calculated.
 */
final readonly class SupplyPlan
{
    /**
     * @param list<SupplyMonth> $months
     * @param list<Delivery>    $deliveries
     */
    public function __construct(
        public BudgetMaterial $material,
        public MaterialNeed $need,
        public ?WilsonResult $wilson,
        public ?BigDecimal $orderQuantity,
        public array $months,
        public array $deliveries,
        public ?string $refusal,
    ) {
    }

    public function purchasesTotal(): Money
    {
        return Money::sum(array_map(static fn (SupplyMonth $month): Money => $month->purchases, $this->months));
    }
}
