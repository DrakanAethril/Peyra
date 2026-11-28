<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The roundings of investment and financing (lot 5, step 5.5), each written once:
 *
 * - every amount (a tax, a discounted flow, an interest, an annuity, a depreciation) is the exact
 *   figure rounded half up to the cent; a discounted flow is rounded flow by flow, and the net
 *   present value is the sum of the rounded discounted flows - as the table shows them;
 * - a discount coefficient (1 + i)⁻ᵏ is exact in the calculation, shown to six decimals;
 * - the internal rate of return is searched by bisection until the interval is narrower than
 *   10⁻¹⁰ (IRR_TOLERANCE), then rounded half up to the hundredth of a percent;
 * - the profitability index is rounded half up to two decimals;
 * - the payback period is linear within its year, in days of a 360-day year, rounded half up to
 *   the day;
 * - a straight-line depreciation is the cost ÷ the years, half up to the cent, the last year taking
 *   the rest so that the plan adds up to the cost; a loan's constant amortisation likewise, so that
 *   the amortisations add up to the capital.
 */
final class InvestmentRounding
{
    /** The width under which the bisection of the IRR stops, as a rate (not a percent). */
    public const string IRR_TOLERANCE = '0.0000000001';

    public static function cents(BigNumber $cents): Money
    {
        return Money::cents(BigRational::of($cents)->toScale(0, RoundingMode::HalfUp)->toInt());
    }

    /** `rate` percent of an amount, half up to the cent. */
    public static function percent(Money $amount, BigDecimal $rate): Money
    {
        return self::cents(BigRational::of($amount->cents)->multipliedBy($rate)->dividedBy(100));
    }

    public static function coefficient(BigRational $coefficient): BigDecimal
    {
        return $coefficient->toScale(6, RoundingMode::HalfUp);
    }

    /** A rate (0,1234) as a percent to the hundredth (12,34). */
    public static function ratePercent(BigDecimal $rate): BigDecimal
    {
        return $rate->multipliedBy(100)->toScale(2, RoundingMode::HalfUp);
    }

    public static function index(BigRational $index): BigDecimal
    {
        return $index->toScale(2, RoundingMode::HalfUp);
    }

    public static function days(BigRational $days): int
    {
        return $days->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /**
     * An amount spread evenly over periods, half up to the cent, the last taking the rest.
     *
     * @return list<Money>
     */
    public static function evenly(Money $amount, int $periods): array
    {
        $share = self::cents(BigRational::ofFraction($amount->cents, max(1, $periods)));
        $parts = [];
        $left = $amount;
        for ($k = 1; $k <= $periods; ++$k) {
            $part = $k === $periods ? $left : $share;
            $parts[] = $part;
            $left = $left->minus($part);
        }

        return $parts;
    }
}
