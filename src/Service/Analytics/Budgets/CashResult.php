<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/**
 * The budgets of investments, VAT and cash calculated (lot 5, step 5.3). `vat` holds, by month,
 * `collected`, `purchases`, `external`, `investments` (deductible on each), `deductible`, `carried`
 * (the credit carried from the month before), `due`, `credit` (carried forward) and `paid` (the
 * month before's due); `receipts` and `payments` their lines by month and their `total`.
 */
final readonly class CashResult
{
    public const array RECEIPTS = [
        'sales' => 'Ventes encaissées (TTC)',
        'receivables' => 'Créances clients d’ouverture',
        'loan' => 'Emprunt',
    ];
    public const array PAYMENTS = [
        'purchases' => 'Achats de matières payés (TTC)',
        'payables' => 'Dettes fournisseurs d’ouverture',
        'liabilities' => 'Dettes fiscales et sociales d’ouverture',
        'external' => 'Charges externes (TTC)',
        'personnel' => 'Charges de personnel',
        'investments' => 'Investissements (TTC)',
        'vat' => 'TVA à décaisser',
        'repayment' => 'Remboursement d’emprunt',
        'interest' => 'Intérêts d’emprunt',
    ];

    /**
     * @param list<InvestmentPlan>       $investments
     * @param list<Money>                $depreciation every depreciation of the month, existing and new
     * @param list<Money>                $salesTtc
     * @param list<Money>                $purchasesTtc
     * @param array<string, list<Money>> $vat
     * @param array<string, list<Money>> $receipts
     * @param array<string, list<Money>> $payments
     * @param list<Money>                $openingCash
     * @param list<Money>                $closingCash
     */
    public function __construct(
        public CashInput $input,
        public array $investments,
        public array $depreciation,
        public array $salesTtc,
        public array $purchasesTtc,
        public array $vat,
        public array $receipts,
        public array $payments,
        public array $openingCash,
        public array $closingCash,
        public Money $uncollectedSales,
        public Money $unpaidPurchases,
        public Money $financingNeed,
        public ?int $needMonth,
    ) {
    }

    /** The last month's VAT: due (positive) or credit carried forward (negative). */
    public function vatPosition(): Money
    {
        $last = \count($this->closingCash) - 1;

        return $last < 0 ? Money::zero() : $this->vat['due'][$last]->minus($this->vat['credit'][$last]);
    }

    public function closingCash(): Money
    {
        return [] === $this->closingCash ? $this->input->opening->cash : $this->closingCash[\count($this->closingCash) - 1];
    }

    /** @return array<string, Money> every figure a student finds, by cell id */
    public function cells(): array
    {
        $cells = [];
        foreach ($this->investments as $i => $plan) {
            $cells['invest.'.$i.'.vat'] = $plan->vat;
            $cells['invest.'.$i.'.monthly'] = $plan->monthly;
        }
        foreach ($this->closingCash as $m => $closing) {
            foreach (['collected', 'deductible', 'due'] as $line) {
                $cells['vat.'.$line.'.'.$m] = $this->vat[$line][$m];
            }
            $cells['cash.receipts.'.$m] = $this->receipts['total'][$m];
            $cells['cash.payments.'.$m] = $this->payments['total'][$m];
            $cells['cash.closing.'.$m] = $closing;
        }
        $cells['cash.need'] = $this->financingNeed;

        return $cells;
    }
}
