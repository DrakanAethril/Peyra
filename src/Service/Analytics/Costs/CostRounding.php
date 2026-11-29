<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The roundings of the cost calculations (lot 5, step 5.2), each written once:
 *
 * - an exact amount (a total found by the reciprocal services' equations) is rounded half up to
 *   the cent;
 * - a quantity times a unit cost (materials, hours, units of work, an exit of stock) is rounded
 *   half up to the cent;
 * - an amount divided by a quantity (the cost of a unit of work, a unit cost, a CMUP) is rounded
 *   half up to the cent, and the rounded cost is what multiplies afterwards - as a student does;
 * - an amount shared out at rates goes to the cent by largest remainders, so that the shares
 *   always add up to the amount (the first named wins a tie);
 * - a ratio of the partial costs (a rate in percent, the operating leverage, a quantity or a number
 *   of days at the threshold) is calculated exactly and shown - and compared - to two decimals, half
 *   up; the activity coefficient of the rational imputation to four;
 * - the units to sell to reach the threshold are its exact quantity rounded up to the whole unit,
 *   and the point mort is the day the exact number of days ends on (rounded up, the first day of the
 *   period being day 1).
 */
final class CostRounding
{
    /** A ratio to two decimals: 65,48 (%), 1,03, 2,73 (days). */
    public static function hundredths(BigNumber $value): BigDecimal
    {
        return BigRational::of($value)->toScale(2, RoundingMode::HalfUp);
    }

    /** The activity coefficient: 0,9583. */
    public static function coefficient(BigNumber $value): BigDecimal
    {
        return BigRational::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    /** The whole units that reach an exact quantity (a positive one). */
    public static function wholeUnitsUp(BigNumber $quantity): int
    {
        return BigRational::of($quantity)->toScale(0, RoundingMode::Up)->toInt();
    }

    public static function cents(BigNumber $euros): Money
    {
        return Money::cents(BigRational::of($euros)->multipliedBy(100)->toScale(0, RoundingMode::HalfUp)->toInt());
    }

    public static function times(BigDecimal $quantity, Money $unit): Money
    {
        return $unit->times($quantity, RoundingMode::HalfUp);
    }

    /** Null for no quantity: nothing to divide by. */
    public static function per(Money $amount, BigDecimal $quantity): ?Money
    {
        if ($quantity->isZero()) {
            return null;
        }

        return Money::cents(BigDecimal::of($amount->cents)->dividedBy($quantity, 0, RoundingMode::HalfUp)->toInt());
    }

    /**
     * @param array<string, BigNumber> $weights positive, by recipient (a code, never digits alone), in the order named
     *
     * @return array<string, Money> the amount shared out in proportion to the weights, to the cent
     */
    public static function share(Money $amount, array $weights): array
    {
        $total = BigRational::zero();
        foreach ($weights as $weight) {
            $total = $total->plus($weight);
        }
        if ([] === $weights || $total->isZero()) {
            return [];
        }
        $sign = $amount->isNegative() ? -1 : 1;
        $cents = abs($amount->cents);
        $floors = [];
        $remainders = [];
        foreach ($weights as $code => $weight) {
            $raw = BigRational::of($cents)->multipliedBy($weight)->dividedBy($total);
            $floor = $raw->toScale(0, RoundingMode::Floor)->toBigInteger();
            $floors[$code] = $floor->toInt();
            $remainders[$code] = $raw->minus($floor);
        }
        $left = $cents - array_sum($floors);
        $order = array_keys($weights);
        $position = array_flip($order);
        usort($order, static fn (string $a, string $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $position[$a] <=> $position[$b]);
        foreach (\array_slice($order, 0, $left) as $code) {
            ++$floors[$code];
        }
        $shares = [];
        foreach (array_keys($weights) as $code) {
            $shares[$code] = Money::cents($sign * $floors[$code]);
        }

        return $shares;
    }
}
