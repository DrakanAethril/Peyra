<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/**
 * The balance sheet a budget opens on (lot 5, step 5.3), as typed: five headings on the assets side,
 * four on the other. What of the receivables and the debts is collected or paid during the budget
 * is a monthly line (BudgetCashLine); the rest stays on the closing balance sheet, and the other
 * assets (prepaid charges, VAT to recover, stocks outside the budget…) stay there whole.
 */
final readonly class OpeningBalance
{
    public const array FIELDS = ['fixedAssets', 'stocks', 'receivables', 'otherAssets', 'cash', 'equity', 'loans', 'payables', 'liabilities'];

    public function __construct(
        public Money $fixedAssets,
        public Money $stocks,
        public Money $receivables,
        public Money $otherAssets,
        public Money $cash,
        public Money $equity,
        public Money $loans,
        public Money $payables,
        public Money $liabilities,
    ) {
    }

    public function assets(): Money
    {
        return Money::sum([$this->fixedAssets, $this->stocks, $this->receivables, $this->otherAssets, $this->cash]);
    }

    public function liabilitiesAndEquity(): Money
    {
        return Money::sum([$this->equity, $this->loans, $this->payables, $this->liabilities]);
    }
}
