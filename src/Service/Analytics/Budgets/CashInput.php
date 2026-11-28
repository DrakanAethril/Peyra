<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\BudgetCashLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What the cash budget is worked out from (lot 5, step 5.3): the sales and the purchases of
 * materials excluding VAT, month by month (BudgetPlan's), the VAT rate, the share of a month's sales
 * collected - or of its purchases paid - the same month, a month and two months later (percents),
 * the opening balance sheet, the monthly lines and the investments.
 */
final readonly class CashInput
{
    /**
     * @param list<\DateTimeImmutable>  $months
     * @param list<Money>               $sales       one per month, excluding VAT
     * @param list<Money>               $purchases   one per month, excluding VAT
     * @param list<BigDecimal>          $collection  three percents
     * @param list<BigDecimal>          $payment     three percents
     * @param array<string, list<Money>> $lines      by BudgetCashLine value, one per month
     * @param list<Investment>          $investments
     */
    public function __construct(
        public array $months,
        public array $sales,
        public array $purchases,
        public BigDecimal $vatRate,
        public array $collection,
        public array $payment,
        public OpeningBalance $opening,
        public array $lines,
        public array $investments,
    ) {
    }

    /** @return list<Money> */
    public function line(BudgetCashLine $line): array
    {
        $values = [];
        foreach ($this->months as $m => $month) {
            $values[] = $this->lines[$line->value][$m] ?? Money::zero();
        }

        return $values;
    }
}
