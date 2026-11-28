<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/**
 * The financing plan of the project (lot 5, step 5.5), a pure function: year by year, the resources
 * (the CAF after the loan's interest, the owners' contribution and the loan at the start, the resale
 * value net of tax and the working capital recovered the last year) and the uses (the investment and
 * the working capital at the start, the loan's repayments), their gap and the cash at the year's end
 * from the opening cash. The CAF's income tax is the rate × (EBE − depreciation − interest), to the
 * cent (InvestmentRounding).
 */
final class FundingPlan
{
    /** @var list<FundingPlanYear> */
    public readonly array $years;

    public function __construct(public readonly ProjectInput $project, public readonly ?LoanSchedule $loan, public readonly Money $contribution, public readonly Money $openingCash)
    {
        $zero = Money::zero();
        $depreciation = $project->depreciation();
        $cash = $openingCash;
        $years = [];
        if (null !== $loan && $loan->periods > $project->years) {
            throw new \InvalidArgumentException('The loan is repaid within the project\'s life.');
        }
        for ($k = 0; $k <= $project->years; ++$k) {
            $row = $loan?->row($k);
            $caf = $zero;
            if ($k >= 1) {
                $ebe = $project->revenues[$k - 1]->minus($project->charges[$k - 1]);
                $interest = $row?->interest ?? $zero;
                $tax = InvestmentRounding::percent($ebe->minus($depreciation[$k - 1])->minus($interest), $project->taxRate);
                $caf = $ebe->minus($interest)->minus($tax);
            }
            $isLast = $k === $project->years;
            $year = new FundingPlanYear(
                $k,
                $caf,
                0 === $k ? $contribution : $zero,
                0 === $k ? ($loan?->capital ?? $zero) : $zero,
                $isLast ? $project->residual->minus(InvestmentRounding::percent($project->residual, $project->taxRate)) : $zero,
                $isLast ? $project->workingCapital : $zero,
                0 === $k ? $project->amount : $zero,
                0 === $k ? $project->workingCapital : $zero,
                $row?->amortization ?? $zero,
                $cash,
            );
            $cash = $cash->plus($year->gap());
            $years[] = new FundingPlanYear($k, $year->caf, $year->contribution, $year->borrowed, $year->residual, $year->recovered, $year->investment, $year->workingCapital, $year->repayment, $cash);
        }
        $this->years = $years;
    }

    /** The lowest cash at a year's end, the plan's test: negative, the plan does not hold. */
    public function lowestCash(): Money
    {
        $lowest = $this->openingCash;
        foreach ($this->years as $year) {
            if ($year->closingCash->compareTo($lowest) < 0) {
                $lowest = $year->closingCash;
            }
        }

        return $lowest;
    }
}
