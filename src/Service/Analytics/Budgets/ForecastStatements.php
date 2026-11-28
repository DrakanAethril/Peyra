<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\BudgetCashLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The forecast income statement and balance sheet (lot 5, step 5.3), a pure function over the
 * budgets already calculated:
 *
 * - the income statement, month by month: sales and purchases of materials excluding VAT, the
 *   change in stocks (the stocks at the month's start less those at its end: materials at their
 *   purchase price, products at their unit cost), external charges, personnel, depreciation
 *   (existing and new), interest; the income tax on the whole budget's profit, at its rate;
 * - the balance sheet at the budget's end, from the opening one: fixed assets plus investments less
 *   depreciation, the closing stocks, the receivables left plus the sales not yet collected, a VAT
 *   credit, the cash; equity, the result, the loans plus the new one less the repayments, the debts
 *   left plus the purchases not yet paid, the VAT due and the tax, a bank overdraft. Every flow has
 *   its two sides, so it balances whenever the opening one does.
 */
final class ForecastStatements
{
    public const array INCOME = [
        'sales' => 'Ventes de produits (HT)',
        'purchases' => 'Achats de matières (HT)',
        'stocks' => 'Variation des stocks (initial − final)',
        'external' => 'Charges externes',
        'personnel' => 'Charges de personnel',
        'depreciation' => 'Dotations aux amortissements',
        'interest' => 'Charges financières',
    ];
    public const array ASSETS = [
        'fixedAssets' => 'Immobilisations nettes',
        'stocks' => 'Stocks',
        'receivables' => 'Créances clients',
        'otherAssets' => 'Autres actifs',
        'vatCredit' => 'Crédit de TVA',
        'cash' => 'Disponibilités',
    ];
    public const array LIABILITIES = [
        'equity' => 'Capitaux propres (hors résultat)',
        'result' => 'Résultat prévisionnel',
        'loans' => 'Emprunts et dettes financières',
        'payables' => 'Dettes fournisseurs',
        'liabilities' => 'Dettes fiscales et sociales',
        'overdraft' => 'Concours bancaires',
    ];

    /** @param array<string, Money> $unitCosts by product code: what a product in stock is worth */
    public static function compute(CashResult $cash, BudgetResult $plan, array $unitCosts, BigDecimal $taxRate): StatementsResult
    {
        $input = $cash->input;
        $count = \count($input->months);
        $stocks = [];
        for ($m = 0; $m < $count; ++$m) {
            $values = [];
            foreach ($plan->supplies as $supply) {
                if ([] !== $supply->months) {
                    $values[] = BudgetRounding::times($supply->months[$m]->closing, $supply->material->price);
                }
            }
            foreach ($plan->products as $product) {
                $values[] = BudgetRounding::times($product->product->finalStocks[$m], $unitCosts[$product->product->code] ?? Money::zero());
            }
            $stocks[] = Money::sum($values);
        }

        $lines = [
            'sales' => $input->sales,
            'purchases' => $input->purchases,
            'stocks' => [],
            'external' => $input->line(BudgetCashLine::External),
            'personnel' => $input->line(BudgetCashLine::Personnel),
            'depreciation' => $cash->depreciation,
            'interest' => $input->line(BudgetCashLine::Interest),
        ];
        $before = $input->opening->stocks;
        foreach ($stocks as $closing) {
            $lines['stocks'][] = $before->minus($closing);
            $before = $closing;
        }
        $results = [];
        for ($m = 0; $m < $count; ++$m) {
            $charges = Money::sum(array_map(static fn (string $line): Money => $lines[$line][$m], ['purchases', 'stocks', 'external', 'personnel', 'depreciation', 'interest']));
            $results[] = $lines['sales'][$m]->minus($charges);
        }
        $beforeTax = Money::sum($results);
        $tax = $beforeTax->isPositive() ? BudgetRounding::percent($beforeTax, $taxRate) : Money::zero();
        $net = $beforeTax->minus($tax);

        $opening = $input->opening;
        $vat = $cash->vatPosition();
        $closingCash = $cash->closingCash();
        $assets = [
            'fixedAssets' => $opening->fixedAssets->plus(Money::sum(array_map(static fn (InvestmentPlan $i): Money => $i->investment->amount, $cash->investments)))->minus(Money::sum($cash->depreciation)),
            'stocks' => [] === $stocks ? $opening->stocks : $stocks[$count - 1],
            'receivables' => $opening->receivables->minus(Money::sum($input->line(BudgetCashLine::Receivables)))->plus($cash->uncollectedSales),
            'otherAssets' => $opening->otherAssets,
            'vatCredit' => $vat->isNegative() ? $vat->negated() : Money::zero(),
            'cash' => $closingCash->isNegative() ? Money::zero() : $closingCash,
        ];
        $liabilities = [
            'equity' => $opening->equity,
            'result' => $net,
            'loans' => $opening->loans->plus(Money::sum($input->line(BudgetCashLine::Loan)))->minus(Money::sum($input->line(BudgetCashLine::Repayment))),
            'payables' => $opening->payables->minus(Money::sum($input->line(BudgetCashLine::Payables)))->plus($cash->unpaidPurchases),
            'liabilities' => $opening->liabilities->minus(Money::sum($input->line(BudgetCashLine::Liabilities)))->plus($vat->isPositive() ? $vat : Money::zero())->plus($tax),
            'overdraft' => $closingCash->isNegative() ? $closingCash->negated() : Money::zero(),
        ];

        return new StatementsResult($input->months, $lines, $results, $stocks, $beforeTax, $taxRate, $tax, $net, $assets, $liabilities);
    }
}
