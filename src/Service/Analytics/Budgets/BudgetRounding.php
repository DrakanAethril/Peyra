<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Analytics\Costs\CostRounding;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The roundings of the budgets (lot 5, step 5.3), each written once:
 *
 * - the least-squares coefficients a and b are calculated exactly, then each rounded half up to two
 *   decimals, and the rounded a and b are what the trend is drawn with - as a student does;
 * - a centred moving average, a seasonal coefficient (after its correction) and a forecast are
 *   rounded half up to two decimals; the rounded figure is what is used afterwards;
 * - a ratio to the trend or to the moving average is kept exact, shown to four decimals;
 * - a quantity sold, produced or needed is the exact product of the typed quantities (decimals give
 *   decimals), compared to two decimals;
 * - an amount (a quantity times a price, the costs of the Wilson model) is rounded half up to the
 *   cent (CostRounding::times, CostRounding::cents);
 * - the economic quantity (√ of an exact fraction) and the number of orders and the period between
 *   them are rounded half up to two decimals, the rounded quantity being the one ordered;
 * - a delivery falls on the day the stock reaches the safety stock, rounded up to the whole day
 *   (the first day of the month being day 1);
 * - a percentage of an amount (the VAT of a month's sales, purchases or charges, of an investment;
 *   the income tax) is rounded half up to the cent, flow by flow and month by month;
 * - an amount spread over its terms (sales collected or purchases paid the same month, a month and
 *   two months later) goes to the cent by largest remainders, so that the terms add up to it;
 * - a month's straight-line depreciation is the cost ÷ (years × 12), rounded half up to the cent;
 * - a variance that is a quantity times a price is rounded half up to the cent; the variance that
 *   splits a total last (price, composition, budget) is the rest, so that the parts add up to the
 *   global variance.
 */
final class BudgetRounding
{
    public static function hundredths(BigNumber $value): BigDecimal
    {
        return CostRounding::hundredths($value);
    }

    /** A ratio as shown: 1,0423. */
    public static function shown(BigNumber $value): BigDecimal
    {
        return BigRational::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    public static function times(BigDecimal $quantity, Money $unit): Money
    {
        return CostRounding::times($quantity, $unit);
    }

    public static function cents(BigNumber $euros): Money
    {
        return CostRounding::cents($euros);
    }

    /**
     * The square root of a positive fraction, rounded half up to two decimals - exactly: the whole
     * part of √(x × 10⁴) is that of √⌊x × 10⁴⌋, and it rounds up when x × 10⁴ ≥ (n + ½)².
     */
    public static function squareRootHundredths(BigRational $value): BigDecimal
    {
        if ($value->isNegative()) {
            throw new \InvalidArgumentException('No square root of a negative number.');
        }
        $scaled = $value->multipliedBy(10_000);
        $root = $scaled->getIntegralPart()->sqrt(RoundingMode::Floor);
        $half = BigRational::of($root)->plus(BigRational::ofFraction(1, 2));
        if ($scaled->isGreaterThanOrEqualTo($half->multipliedBy($half))) {
            $root = $root->plus(1);
        }

        return BigDecimal::ofUnscaledValue($root, 2);
    }

    /** `rate` percent of an amount, half up to the cent. */
    public static function percent(Money $amount, BigDecimal $rate): Money
    {
        return CostRounding::cents(BigRational::of($amount->cents)->multipliedBy($rate)->dividedBy(10_000));
    }

    /**
     * An amount spread over terms in percent (one per month of delay), to the cent by largest
     * remainders.
     *
     * @param list<BigDecimal> $percents
     *
     * @return list<Money> one per term
     */
    public static function terms(Money $amount, array $percents): array
    {
        $weights = [];
        foreach ($percents as $k => $percent) {
            if ($percent->isPositive()) {
                $weights['m'.$k] = $percent;
            }
        }
        $shares = CostRounding::share($amount, $weights);
        $terms = [];
        foreach ($percents as $k => $percent) {
            $terms[] = $shares['m'.$k] ?? Money::zero();
        }

        return $terms;
    }

    /** A month of straight-line depreciation over a number of years. */
    public static function monthlyDepreciation(Money $amount, int $years): Money
    {
        return CostRounding::cents(BigRational::of($amount->cents)->dividedBy(100 * 12 * max(1, $years)));
    }

    /** The day of a month a delivery falls on: the elapsed days rounded up, day 1 at the least. */
    public static function day(BigRational $elapsed): int
    {
        return max(1, $elapsed->toScale(0, RoundingMode::Ceiling)->toInt());
    }
}
