<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/**
 * The balance sheet a budget opens on (lot 5, step 5.3), as typed: four headings each side. What of
 * the receivables and the debts is collected or paid during the budget is a monthly line
 * (BudgetCashLine); the rest stays on the closing balance sheet.
 */
final readonly class OpeningBalance
{
    public const array FIELDS = ['fixedAssets', 'stocks', 'receivables', 'cash', 'equity', 'loans', 'payables', 'liabilities'];

    public function __construct(
        public Money $fixedAssets,
        public Money $stocks,
        public Money $receivables,
        public Money $cash,
        public Money $equity,
        public Money $loans,
        public Money $payables,
        public Money $liabilities,
    ) {
    }

    public static function label(string $field): string
    {
        return match ($field) {
            'fixedAssets' => 'Immobilisations nettes',
            'stocks' => 'Stocks',
            'receivables' => 'Créances clients',
            'cash' => 'Disponibilités',
            'equity' => 'Capitaux propres',
            'loans' => 'Emprunts',
            'payables' => 'Dettes fournisseurs',
            default => 'Dettes fiscales et sociales',
        };
    }

    public function assets(): Money
    {
        return Money::sum([$this->fixedAssets, $this->stocks, $this->receivables, $this->cash]);
    }

    public function liabilitiesAndEquity(): Money
    {
        return Money::sum([$this->equity, $this->loans, $this->payables, $this->liabilities]);
    }
}
