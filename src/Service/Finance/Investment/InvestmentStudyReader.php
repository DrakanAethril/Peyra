<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Entity\Finance\InvestmentStudy;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** Works a study's tables out from its hypotheses, at each display (lot 5, step 5.5). */
final class InvestmentStudyReader
{
    public static function calculate(InvestmentStudy $study): InvestmentCalculation
    {
        $saved = $study->getProject();
        if (null === $saved) {
            return new InvestmentCalculation(null, null, null, null);
        }
        $project = new ProjectInput(
            Money::cents($saved['amount']),
            $saved['years'],
            Money::cents($saved['residual']),
            Money::cents($saved['workingCapital']),
            BigDecimal::of($saved['discountRate']),
            BigDecimal::of($saved['taxRate']),
            array_map(Money::cents(...), array_pad($saved['revenues'], $saved['years'], 0)),
            array_map(Money::cents(...), array_pad($saved['charges'], $saved['years'], 0)),
        );
        $financing = $study->getFinancing();
        $loan = $financing['loanCapital'] > 0 && $financing['loanYears'] >= 1 && $financing['loanYears'] <= $saved['years']
            ? new LoanSchedule(LoanMode::tryFrom($financing['loanMode']) ?? LoanMode::Annuity, Money::cents($financing['loanCapital']), BigDecimal::of($financing['loanRate']), $financing['loanYears'])
            : null;
        $lease = $financing['rent'] > 0 && $financing['leaseYears'] >= 1 ? new LeaseInput(Money::cents($financing['rent']), $financing['leaseYears'], Money::cents($financing['option'])) : null;

        return new InvestmentCalculation(
            new InvestmentProject($project),
            $loan,
            new FinancingComparison($project, $loan, $lease),
            new FundingPlan($project, $loan, Money::cents($financing['contribution']), Money::cents($financing['openingCash'])),
        );
    }
}
