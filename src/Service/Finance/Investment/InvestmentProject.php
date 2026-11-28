<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The choice of an investment (lot 5, step 5.5), a pure function over a project's hypotheses: the
 * net cash flows year by year, their discounted values, the net present value, the internal rate
 * of return, the discounted payback period and the profitability index. Roundings: InvestmentRounding.
 *
 * - income tax is the rate × (EBE − depreciation), negative when that is a loss (a saving on the
 *   company's other profits, as the manuals have it); the resale value, fully depreciated, is taxed
 *   at the same rate;
 * - flows fall at the end of each year, the outlay and the working capital at year 0, the working
 *   capital recovered at the end of the last year.
 */
final class InvestmentProject
{
    /** @var list<ProjectYear> year 0, then each year of the project's life */
    public readonly array $years;
    public readonly Money $npv;
    /** The IRR as a rate (0,1234), null when the flows do not change sign once in the range searched. */
    public readonly ?BigDecimal $irr;
    public readonly ?BigDecimal $index;
    /** @var array{years: int, months: int, days: int}|null the discounted payback, null when never reached */
    public readonly ?array $payback;

    public function __construct(public readonly ProjectInput $input)
    {
        $rate = BigRational::of($input->discountRate)->dividedBy(100);
        $depreciation = $input->depreciation();
        $zero = Money::zero();
        $years = [];
        $cumulative = $zero;
        $outlay = $input->capital()->negated();
        $years[] = new ProjectYear(0, $zero, $zero, $zero, $zero, $input->amount->negated(), $input->workingCapital->negated(), $zero, $outlay, BigRational::of(1), $outlay, $outlay);
        $cumulative = $outlay;
        for ($k = 1; $k <= $input->years; ++$k) {
            $revenue = $input->revenues[$k - 1];
            $charges = $input->charges[$k - 1];
            $tax = InvestmentRounding::percent($revenue->minus($charges)->minus($depreciation[$k - 1]), $input->taxRate);
            $last = $k === $input->years;
            $residual = $last ? $input->residual->minus(InvestmentRounding::percent($input->residual, $input->taxRate)) : $zero;
            $recovered = $last ? $input->workingCapital : $zero;
            $flow = $revenue->minus($charges)->minus($tax)->plus($residual)->plus($recovered);
            $coefficient = BigRational::of(1)->dividedBy(BigRational::of(1)->plus($rate)->power($k));
            $discounted = InvestmentRounding::cents($coefficient->multipliedBy($flow->cents));
            $cumulative = $cumulative->plus($discounted);
            $years[] = new ProjectYear($k, $revenue, $charges, $depreciation[$k - 1], $tax, $zero, $recovered, $residual, $flow, $coefficient, $discounted, $cumulative);
        }
        $this->years = $years;
        $this->npv = Money::sum(array_map(static fn (ProjectYear $year): Money => $year->discounted, $years));
        $this->irr = self::irr($this->flows());
        $capital = $input->capital();
        $this->index = $capital->isPositive() ? InvestmentRounding::index(BigRational::ofFraction($this->npv->plus($capital)->cents, $capital->cents)) : null;
        $this->payback = self::payback($years);
    }

    /** @return list<Money> the net cash flows, year 0 first */
    public function flows(): array
    {
        return array_map(static fn (ProjectYear $year): Money => $year->flow, $this->years);
    }

    /** The IRR in percent to the hundredth (12,34), null when there is none. */
    public function irrPercent(): ?BigDecimal
    {
        return null === $this->irr ? null : InvestmentRounding::ratePercent($this->irr);
    }

    /**
     * Σ flowₖ ÷ (1 + r)ᵏ in cents, unrounded beyond 30 decimals: what the IRR cancels.
     *
     * @param list<Money> $flows
     */
    public static function npvAt(array $flows, BigDecimal $rate): BigDecimal
    {
        $sum = BigDecimal::zero();
        $growth = BigDecimal::one();
        $base = BigDecimal::one()->plus($rate);
        foreach ($flows as $k => $flow) {
            if ($k > 0) {
                $growth = $growth->multipliedBy($base);
            }
            $sum = $sum->plus(BigDecimal::of($flow->cents)->dividedBy($growth, 30, RoundingMode::HalfEven));
        }

        return $sum;
    }

    /**
     * The rate that cancels the net present value, by bisection between −99 % and 1 000 %, until
     * the interval is narrower than InvestmentRounding::IRR_TOLERANCE. Null unless the value is
     * positive at the low end and negative at the high end (one change of sign: an outlay, then
     * inflows).
     *
     * @param list<Money> $flows
     */
    public static function irr(array $flows): ?BigDecimal
    {
        $low = BigDecimal::of('-0.99');
        $high = BigDecimal::of(10);
        if (!self::npvAt($flows, $low)->isPositive() || !self::npvAt($flows, $high)->isNegative()) {
            return null;
        }
        $tolerance = BigDecimal::of(InvestmentRounding::IRR_TOLERANCE);
        while ($high->minus($low)->isGreaterThan($tolerance)) {
            $middle = $low->plus($high)->dividedBy(2, 14, RoundingMode::HalfEven);
            if (self::npvAt($flows, $middle)->isPositive()) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return $low->plus($high)->dividedBy(2, 14, RoundingMode::HalfEven);
    }

    /**
     * The first year the cumulated discounted flows reach 0, linear within it, in days of 360.
     *
     * @param list<ProjectYear> $years
     *
     * @return array{years: int, months: int, days: int}|null
     */
    private static function payback(array $years): ?array
    {
        for ($k = 1; $k < \count($years); ++$k) {
            $before = $years[$k - 1]->cumulative;
            if ($before->isNegative() && !$years[$k]->cumulative->isNegative() && $years[$k]->discounted->isPositive()) {
                $total = ($k - 1) * 360 + InvestmentRounding::days(BigRational::ofFraction(-$before->cents * 360, $years[$k]->discounted->cents));
                $days = $total % 360;

                return ['years' => intdiv($total, 360), 'months' => intdiv($days, 30), 'days' => $days % 30];
            }
        }

        return null;
    }
}
