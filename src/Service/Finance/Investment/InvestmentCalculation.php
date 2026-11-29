<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/**
 * A study's tables as worked out at one display (InvestmentStudyReader): null where the
 * hypotheses do not give them yet.
 */
final readonly class InvestmentCalculation
{
    public function __construct(
        public ?InvestmentProject $project,
        public ?LoanSchedule $loan,
        public ?FinancingComparison $comparison,
        public ?FundingPlan $plan,
    ) {
    }

    /**
     * The cells a student fills at « Aucun filet », by name: amounts in cents, the IRR in
     * hundredths of a percent, the index in hundredths.
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $cells = [];
        if (null !== $this->project) {
            foreach ($this->project->years as $year) {
                $cells['flow.'.$year->year] = $year->flow;
                if ($year->year > 0) {
                    $cells['disc.'.$year->year] = $year->discounted;
                }
            }
            $cells['npv'] = $this->project->npv;
            $irr = $this->project->irrPercent();
            if (null !== $irr) {
                $cells['irr'] = Money::cents($irr->getUnscaledValue()->toInt());
            }
            if (null !== $this->project->index) {
                $cells['index'] = Money::cents($this->project->index->getUnscaledValue()->toInt());
            }
        }
        foreach ($this->loan->rows ?? [] as $row) {
            $cells['loan.'.$row->period.'.interest'] = $row->interest;
            $cells['loan.'.$row->period.'.amortization'] = $row->amortization;
            $cells['loan.'.$row->period.'.payment'] = $row->payment;
        }
        foreach ($this->comparison->modes ?? [] as $mode) {
            $cells['cost.'.$mode->key] = $mode->cost();
        }
        foreach ($this->plan->years ?? [] as $year) {
            $cells['plan.'.$year->year.'.gap'] = $year->gap();
            $cells['plan.'.$year->year.'.cash'] = $year->closingCash;
        }

        return $cells;
    }
}
