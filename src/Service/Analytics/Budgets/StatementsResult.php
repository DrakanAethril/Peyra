<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** The forecast income statement and balance sheet calculated (lot 5, step 5.3). */
final readonly class StatementsResult
{
    /**
     * @param list<\DateTimeImmutable>   $months
     * @param array<string, list<Money>> $lines       by ForecastStatements::INCOME key, one per month
     * @param list<Money>                $results     the result before tax of each month
     * @param list<Money>                $stocks      the stocks at each month's end
     * @param array<string, Money>       $assets      by ForecastStatements::ASSETS key
     * @param array<string, Money>       $liabilities by ForecastStatements::LIABILITIES key
     */
    public function __construct(
        public array $months,
        public array $lines,
        public array $results,
        public array $stocks,
        public Money $beforeTax,
        public BigDecimal $taxRate,
        public Money $tax,
        public Money $net,
        public array $assets,
        public array $liabilities,
    ) {
    }

    public function total(string $line): Money
    {
        return Money::sum($this->lines[$line] ?? []);
    }

    public function assetsTotal(): Money
    {
        return Money::sum($this->assets);
    }

    public function liabilitiesTotal(): Money
    {
        return Money::sum($this->liabilities);
    }

    public function balanced(): bool
    {
        return $this->assetsTotal()->equals($this->liabilitiesTotal());
    }

    /** @return array<string, Money> every figure a student finds, by cell id */
    public function cells(): array
    {
        $cells = [];
        foreach (array_keys(ForecastStatements::INCOME) as $line) {
            $cells['income.'.$line] = $this->total($line);
        }
        $cells['income.beforeTax'] = $this->beforeTax;
        $cells['income.tax'] = $this->tax;
        $cells['income.net'] = $this->net;
        foreach ([...$this->assets, ...$this->liabilities] as $line => $amount) {
            $cells['balance.'.$line] = $amount;
        }
        $cells['balance.total'] = $this->assetsTotal();

        return $cells;
    }
}
