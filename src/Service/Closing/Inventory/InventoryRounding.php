<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Shared\Money;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Every rounding of the inventory work (step 3.5), half up to the cent, once on the exact result: a
 * share of an amount (a prorata of days), a percentage given in hundredths (« 50,00 % » = 5000), an
 * amount excluding VAT from an amount including it, an amount in a currency at a rate.
 */
final class InventoryRounding
{
    public static function cents(BigNumber $cents): Money
    {
        return Money::cents(BigRational::of($cents)->toScale(0, RoundingMode::HalfUp)->toInt());
    }

    /** `amount` × `part` ÷ `whole`. */
    public static function share(Money $amount, int $part, int $whole): Money
    {
        return $whole <= 0 ? Money::zero() : self::cents(BigRational::ofFraction($amount->cents * $part, $whole));
    }

    /** `amount` × `hundredths` ÷ 10 000: « 50,00 % » of it. */
    public static function percent(Money $amount, int $hundredths): Money
    {
        return self::share($amount, $hundredths, 10000);
    }

    /** The amount excluding VAT of an amount including it at `rate` percent: TTC × 100 ÷ (100 + rate). */
    public static function excludingVat(Money $including, BigNumber $rate): Money
    {
        return self::cents(BigRational::of($including->cents)->multipliedBy(100)->dividedBy(BigRational::of($rate)->plus(100)));
    }

    /** `units` of a currency at `rate` euros each, in euros. */
    public static function converted(BigNumber $units, BigNumber $rate): Money
    {
        return self::cents(BigRational::of($units)->multipliedBy($rate)->multipliedBy(100));
    }
}
