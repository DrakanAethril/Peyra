<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigRational;

/**
 * The comparison of the ways of financing an investment (lot 5, step 5.5), a pure function: for
 * each, the net outflows after the income tax they save, discounted at the project's rate; the
 * least costly is retained. Rules:
 *
 * - self-financing: the cost paid at the start; the depreciation saves tax each year;
 * - the loan: what it does not cover paid at the start, then its payments at the end of each year;
 *   the interest and the depreciation save tax;
 * - leasing: a rent at the start of each year of the lease, saving tax at the end of that year, the
 *   purchase option paid at the end of the lease; the asset is not depreciated by the company (the
 *   option's own depreciation, after the lease, is left out, as most manuals do).
 */
final class FinancingComparison
{
    /** @var list<FinancingMode> self-financing, then the loan and the lease when given */
    public readonly array $modes;

    public function __construct(public readonly ProjectInput $project, public readonly ?LoanSchedule $loan, public readonly ?LeaseInput $lease)
    {
        $depreciation = $project->depreciation();
        $zero = Money::zero();
        $self = [0 => [$project->amount, $zero]];
        foreach ($depreciation as $k => $amount) {
            $self[$k + 1] = [$zero, $amount];
        }
        $modes = [new FinancingMode('self', 'Autofinancement', 'Décaissement du coût à l’origine ; économie d’IS sur les dotations.', $this->dates($self))];
        if (null !== $loan) {
            $flows = [0 => [$project->amount->minus($loan->capital), $zero]];
            $last = max($project->years, $loan->periods);
            for ($k = 1; $k <= $last; ++$k) {
                $row = $loan->row($k);
                $flows[$k] = [$row?->payment ?? $zero, ($row?->interest ?? $zero)->plus($depreciation[$k - 1] ?? $zero)];
            }
            $modes[] = new FinancingMode('loan', 'Emprunt', 'Part non empruntée à l’origine, annuités en fin d’année ; économie d’IS sur les intérêts et les dotations.', $this->dates($flows));
        }
        if (null !== $lease) {
            $flows = [];
            for ($k = 0; $k <= $lease->years; ++$k) {
                $outflow = $k < $lease->years ? $lease->rent : $zero;
                if ($k === $lease->years) {
                    $outflow = $outflow->plus($lease->option);
                }
                $flows[$k] = [$outflow, $k > 0 ? $lease->rent : $zero];
            }
            $modes[] = new FinancingMode('lease', 'Crédit-bail', 'Loyers en début d’année, déductibles l’année même ; levée de l’option à la fin du contrat ; pas de dotation.', $this->dates($flows));
        }
        $this->modes = $modes;
    }

    /** The least costly way, the first named when two cost the same. */
    public function best(): FinancingMode
    {
        $best = $this->modes[0];
        foreach ($this->modes as $mode) {
            if ($mode->cost()->compareTo($best->cost()) < 0) {
                $best = $mode;
            }
        }

        return $best;
    }

    /**
     * @param array<int, array{Money, Money}> $flows by date: the outflow and the deductible amount
     *
     * @return list<FinancingDate>
     */
    private function dates(array $flows): array
    {
        $rate = BigRational::of($this->project->discountRate)->dividedBy(100);
        $dates = [];
        foreach ($flows as $k => [$outflow, $deductible]) {
            $saving = InvestmentRounding::percent($deductible, $this->project->taxRate);
            $coefficient = BigRational::of(1)->dividedBy(BigRational::of(1)->plus($rate)->power($k));
            $dates[] = new FinancingDate($k, $outflow, $deductible, $saving, $coefficient, InvestmentRounding::cents($coefficient->multipliedBy($outflow->minus($saving)->cents)));
        }

        return $dates;
    }
}
