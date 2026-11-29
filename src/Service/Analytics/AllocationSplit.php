<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * An amount shared out at rates in percent, to the cent, by largest remainders (lot 5, step 5.1):
 * the shares sum to the amount times the rates' total, rounded half up once - so an axis at 100 %
 * gives back the line exactly, whatever its rates - and the cents left by the shares rounded down
 * go to the largest remainders, the first named first on a tie.
 */
final class AllocationSplit
{
    /**
     * @param list<BigDecimal> $rates in percent, each positive, their total 100 at most
     *
     * @return list<Money> one share per rate, in order
     */
    public static function split(Money $amount, array $rates): array
    {
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException('A line\'s amount is shared out, never a negative one.');
        }
        $cents = BigDecimal::of($amount->cents);
        $total = BigDecimal::zero();
        $floors = [];
        $remainders = [];
        foreach ($rates as $index => $rate) {
            $total = $total->plus($rate);
            $raw = $cents->multipliedBy($rate)->dividedBy(100, 6, RoundingMode::Unnecessary);
            $floor = $raw->toScale(0, RoundingMode::Floor);
            $floors[$index] = $floor->toInt();
            $remainders[$index] = $raw->minus($floor);
        }
        $target = $cents->multipliedBy($total)->dividedBy(100, 0, RoundingMode::HalfUp)->toInt();
        $left = $target - array_sum($floors);

        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);
        foreach (\array_slice($order, 0, max(0, $left)) as $index) {
            ++$floors[$index];
        }

        return array_map(static fn (int $share): Money => Money::cents($share), $floors);
    }
}
