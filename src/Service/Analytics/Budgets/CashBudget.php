<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\BudgetCashLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The budgets of investments, of VAT and of cash (lot 5, step 5.3), a pure function over a
 * CashInput - the textbook's tables, month by month:
 *
 * - investments: VAT at the rate, paid all included the month they are acquired, depreciated
 *   straight-line from that month (BudgetRounding::monthlyDepreciation);
 * - VAT: collected on the month's sales, deductible on its purchases of materials, external charges
 *   and investments; what is left after the credit carried from the month before is due and paid
 *   the next month (monthly real regime), a negative balance is a credit carried forward;
 * - receipts: each month's sales all included spread over their terms, the opening receivables'
 *   schedule, the loan; payments: the purchases all included over theirs, the opening debts'
 *   schedules, the external charges all included, the personnel, the investments, the VAT, the loan's
 *   repayment and interest;
 * - cash: the opening cash, plus receipts, less payments, month after month; the financing need is
 *   the lowest balance when it is negative.
 */
final class CashBudget
{
    public static function compute(CashInput $input): CashResult
    {
        $count = \count($input->months);
        self::check($input);
        $rate = $input->vatRate;

        $investments = [];
        $investmentVat = array_fill(0, $count, Money::zero());
        $investmentPaid = array_fill(0, $count, Money::zero());
        $newDepreciation = array_fill(0, $count, Money::zero());
        foreach ($input->investments as $investment) {
            $vat = BudgetRounding::percent($investment->amount, $rate);
            $monthly = BudgetRounding::monthlyDepreciation($investment->amount, $investment->years);
            $depreciation = [];
            for ($m = 0; $m < $count; ++$m) {
                $depreciation[] = $m >= $investment->month ? $monthly : Money::zero();
                $newDepreciation[$m] = $newDepreciation[$m]->plus($depreciation[$m]);
            }
            $investmentVat[$investment->month] = $investmentVat[$investment->month]->plus($vat);
            $investmentPaid[$investment->month] = $investmentPaid[$investment->month]->plus($investment->amount)->plus($vat);
            $investments[] = new InvestmentPlan($investment, $vat, $investment->amount->plus($vat), $monthly, $depreciation);
        }

        $external = $input->line(BudgetCashLine::External);
        $vat = ['collected' => [], 'purchases' => [], 'external' => [], 'investments' => $investmentVat, 'deductible' => [], 'carried' => [], 'due' => [], 'credit' => [], 'paid' => []];
        $salesTtc = [];
        $purchasesTtc = [];
        $credit = Money::zero();
        $due = Money::zero();
        for ($m = 0; $m < $count; ++$m) {
            $collected = BudgetRounding::percent($input->sales[$m], $rate);
            $onPurchases = BudgetRounding::percent($input->purchases[$m], $rate);
            $onExternal = BudgetRounding::percent($external[$m], $rate);
            $deductible = Money::sum([$onPurchases, $onExternal, $investmentVat[$m]]);
            $vat['paid'][] = $due;
            $vat['carried'][] = $credit;
            $net = $collected->minus($deductible)->minus($credit);
            $due = $net->isPositive() ? $net : Money::zero();
            $credit = $net->isPositive() ? Money::zero() : $net->negated();
            $vat['collected'][] = $collected;
            $vat['purchases'][] = $onPurchases;
            $vat['external'][] = $onExternal;
            $vat['deductible'][] = $deductible;
            $vat['due'][] = $due;
            $vat['credit'][] = $credit;
            $salesTtc[] = $input->sales[$m]->plus($collected);
            $purchasesTtc[] = $input->purchases[$m]->plus($onPurchases);
        }

        [$collectedSales, $uncollected] = self::spread($salesTtc, $input->collection);
        [$paidPurchases, $unpaid] = self::spread($purchasesTtc, $input->payment);
        $receipts = [
            'sales' => $collectedSales,
            'receivables' => $input->line(BudgetCashLine::Receivables),
            'loan' => $input->line(BudgetCashLine::Loan),
        ];
        $externalPaid = [];
        foreach ($external as $m => $amount) {
            $externalPaid[] = $amount->plus($vat['external'][$m]);
        }
        $payments = [
            'purchases' => $paidPurchases,
            'payables' => $input->line(BudgetCashLine::Payables),
            'liabilities' => $input->line(BudgetCashLine::Liabilities),
            'external' => $externalPaid,
            'personnel' => $input->line(BudgetCashLine::Personnel),
            'investments' => $investmentPaid,
            'vat' => $vat['paid'],
            'repayment' => $input->line(BudgetCashLine::Repayment),
            'interest' => $input->line(BudgetCashLine::Interest),
        ];
        $receipts['total'] = self::totals($receipts, $count);
        $payments['total'] = self::totals($payments, $count);

        $openingCash = [];
        $closingCash = [];
        $balance = $input->opening->cash;
        $need = Money::zero();
        $needMonth = null;
        for ($m = 0; $m < $count; ++$m) {
            $openingCash[] = $balance;
            $balance = $balance->plus($receipts['total'][$m])->minus($payments['total'][$m]);
            $closingCash[] = $balance;
            if ($balance->isNegative() && $balance->negated()->compareTo($need) > 0) {
                $need = $balance->negated();
                $needMonth = $m;
            }
        }
        $depreciation = [];
        foreach ($input->line(BudgetCashLine::Depreciation) as $m => $existing) {
            $depreciation[] = $existing->plus($newDepreciation[$m]);
        }

        return new CashResult($input, $investments, $depreciation, $salesTtc, $purchasesTtc, $vat, $receipts, $payments, $openingCash, $closingCash, $uncollected, $unpaid, $need, $needMonth);
    }

    /** The checks a door makes field by field, made again: a pure function holds its own invariants. */
    private static function check(CashInput $input): void
    {
        $count = \count($input->months);
        if (\count($input->sales) !== $count || \count($input->purchases) !== $count) {
            throw new BudgetRefused('Les ventes et les achats doivent couvrir chaque mois du budget.');
        }
        foreach (['ventes' => $input->collection, 'achats' => $input->payment] as $what => $terms) {
            if (3 !== \count($terms) || 0 !== BigDecimal::sum(BigDecimal::zero(), ...$terms)->compareTo(100)) {
                throw new BudgetRefused(\sprintf('Les délais des %s doivent faire 100 %%.', $what));
            }
        }
        $opening = $input->opening;
        if (!$opening->assets()->equals($opening->liabilitiesAndEquity())) {
            throw new BudgetRefused('Le bilan d’ouverture ne s’équilibre pas.');
        }
        foreach ([BudgetCashLine::Receivables->value => $opening->receivables, BudgetCashLine::Payables->value => $opening->payables, BudgetCashLine::Liabilities->value => $opening->liabilities] as $line => $amount) {
            if (Money::sum($input->line(BudgetCashLine::from($line)))->compareTo($amount) > 0) {
                throw new BudgetRefused('L’échéancier d’un poste du bilan d’ouverture dépasse son montant.');
            }
        }
        foreach ($input->investments as $investment) {
            if ($investment->month < 0 || $investment->month >= $count || $investment->years < 1) {
                throw new BudgetRefused(\sprintf('L’investissement « %s » tombe hors du budget.', $investment->label));
            }
        }
    }

    /**
     * Each month's amount spread over its terms: what falls in each month of the budget, and what
     * falls after its end.
     *
     * @param list<Money>      $amounts
     * @param list<BigDecimal> $percents
     *
     * @return array{list<Money>, Money}
     */
    private static function spread(array $amounts, array $percents): array
    {
        $count = \count($amounts);
        $within = array_fill(0, $count, Money::zero());
        $after = Money::zero();
        foreach ($amounts as $m => $amount) {
            foreach (BudgetRounding::terms($amount, $percents) as $k => $share) {
                if ($m + $k < $count) {
                    $within[$m + $k] = $within[$m + $k]->plus($share);
                } else {
                    $after = $after->plus($share);
                }
            }
        }

        return [$within, $after];
    }

    /**
     * @param array<string, list<Money>> $lines
     *
     * @return list<Money>
     */
    private static function totals(array $lines, int $count): array
    {
        $totals = [];
        for ($m = 0; $m < $count; ++$m) {
            $totals[] = Money::sum(array_map(static fn (array $line): Money => $line[$m], $lines));
        }

        return $totals;
    }
}
