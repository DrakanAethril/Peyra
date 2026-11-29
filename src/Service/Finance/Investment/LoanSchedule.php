<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * A loan's amortisation table (lot 3 inventory and lot 5 financing), a pure function: the capital,
 * the rate of one period in percent (an annual rate for yearly payments, the caller divides it for
 * another periodicity - exactly, as a fraction: 4,10 % ÷ 12) and the number of periods. Each period's
 * interest is the capital still owed × the rate, to the cent; at constant annuities the annuity is C × i ÷ (1 − (1 + i)⁻ⁿ) to the cent
 * (C ÷ n at a nil rate) and the amortisation is what it leaves; at constant amortisation the
 * amortisation is C ÷ n. The last period repays what is left, so that the amortisations add up to
 * the capital exactly (InvestmentRounding).
 */
final class LoanSchedule
{
    /** @var list<LoanRow> */
    public readonly array $rows;

    public function __construct(public readonly LoanMode $mode, public readonly Money $capital, public readonly BigDecimal|BigRational $ratePercent, public readonly int $periods)
    {
        if ($periods < 1 || $capital->isNegative() || $ratePercent->isNegative()) {
            throw new \InvalidArgumentException('A loan has a capital, a rate and at least one period.');
        }
        $rate = BigRational::of($ratePercent)->dividedBy(100);
        $annuity = self::annuity($capital, $rate, $periods);
        $even = InvestmentRounding::evenly($capital, $periods);
        $rows = [];
        $owed = $capital;
        for ($k = 1; $k <= $periods; ++$k) {
            $interest = InvestmentRounding::cents($rate->multipliedBy($owed->cents));
            if ($k === $periods) {
                $amortization = $owed;
            } elseif (LoanMode::Annuity === $mode) {
                $amortization = $annuity->minus($interest);
            } else {
                $amortization = $even[$k - 1];
            }
            $rows[] = new LoanRow($k, $owed, $interest, $amortization, $interest->plus($amortization), $owed->minus($amortization));
            $owed = $owed->minus($amortization);
        }
        $this->rows = $rows;
    }

    /** The constant annuity, to the cent: C × i ÷ (1 − (1 + i)⁻ⁿ), or C ÷ n at a nil rate. */
    public static function annuity(Money $capital, BigRational $rate, int $periods): Money
    {
        if ($rate->isZero()) {
            return InvestmentRounding::cents(BigRational::ofFraction($capital->cents, $periods));
        }
        $growth = BigRational::of(1)->plus($rate)->power($periods);
        $discount = BigRational::of(1)->minus(BigRational::of(1)->dividedBy($growth));

        return InvestmentRounding::cents($rate->multipliedBy($capital->cents)->dividedBy($discount));
    }

    public function totalInterest(): Money
    {
        return Money::sum(array_map(static fn (LoanRow $row): Money => $row->interest, $this->rows));
    }

    public function totalAmortization(): Money
    {
        return Money::sum(array_map(static fn (LoanRow $row): Money => $row->amortization, $this->rows));
    }

    public function totalPayments(): Money
    {
        return Money::sum(array_map(static fn (LoanRow $row): Money => $row->payment, $this->rows));
    }

    /** The row of a period, null outside the loan. */
    public function row(int $period): ?LoanRow
    {
        return $this->rows[$period - 1] ?? null;
    }
}
