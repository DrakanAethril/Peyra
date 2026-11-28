<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The roundings of the financial analysis (lot 5, step 5.4), written once: every amount is a sum or a
 * difference of amounts in cents, never rounded; a share or a ratio is the exact quotient rounded
 * half up to two decimals (a percentage: 23,47 %; a number of times: 1,73; a number of days: 41,54),
 * null when the whole is zero.
 */
final class AnalysisRounding
{
    /** The part as a percentage of the whole, to two decimals. */
    public static function percent(Money $part, Money $whole): ?BigDecimal
    {
        if ($whole->isZero()) {
            return null;
        }

        return BigRational::of($part->toDecimal())->multipliedBy(100)->dividedBy($whole->toDecimal())->toScale(2, RoundingMode::HalfUp);
    }

    /** `part / whole × factor` (a percentage: 100; a number of days: the days of the period), to two decimals. */
    public static function ratio(Money $part, Money $whole, BigRational|int $factor = 1): ?BigDecimal
    {
        if ($whole->isZero()) {
            return null;
        }

        return BigRational::of($part->toDecimal())->multipliedBy($factor)->dividedBy($whole->toDecimal())->toScale(2, RoundingMode::HalfUp);
    }
}
