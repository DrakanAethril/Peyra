<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Service\EInvoicing\Platform\PaymentByRate;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * A payment split by VAT rate for the status 212 Encaissée (step 6.3e), each case computed by hand:
 * in proportion to the totals including tax by rate, the rounding's cents on the largest total, and
 * what is left exactly when the payment settles the rest of the invoice.
 */
final class PaymentByRateTest extends TestCase
{
    public function testOneRateTakesTheWholePayment(): void
    {
        self::assertEquals(['20' => Money::cents(50_000)], PaymentByRate::split(Money::cents(50_000), ['20' => Money::cents(120_000)]));
    }

    public function testTwoRatesShareInProportion(): void
    {
        // 1 000,00 over 1 200,00 (20 %) and 550,00 (10 %), 1 750,00 in all:
        // 1 000 x 1 200 / 1 750 = 685,714 -> 685,71 ; 1 000 x 550 / 1 750 = 314,286 -> 314,29 ; 1 000,00 in all.
        self::assertEquals(
            ['20' => Money::cents(68_571), '10' => Money::cents(31_429)],
            PaymentByRate::split(Money::cents(100_000), ['20' => Money::cents(120_000), '10' => Money::cents(55_000)]),
        );
    }

    public function testTheRoundingsCentGoesToTheLargestTotal(): void
    {
        // 0,05 over two totals of 100,00: 0,025 each, rounded half up to 0,03 - 0,06 in all, one cent too many,
        // taken back from the first largest total (20 %): 0,02 and 0,03.
        self::assertEquals(
            ['20' => Money::cents(2), '10' => Money::cents(3)],
            PaymentByRate::split(Money::cents(5), ['20' => Money::cents(10_000), '10' => Money::cents(10_000)]),
        );
        // 100,00 over three equal totals: 33,33 three times, 99,99; the missing cent goes to the first.
        self::assertEquals(
            ['20' => Money::cents(3_334), '10' => Money::cents(3_333), '5.5' => Money::cents(3_333)],
            PaymentByRate::split(Money::cents(10_000), ['20' => Money::cents(10_000), '10' => Money::cents(10_000), '5.5' => Money::cents(10_000)]),
        );
    }

    public function testTheLastPaymentTakesWhatIsLeftAtEachRate(): void
    {
        // After 685,71 and 314,29 declared, 750,00 settles 514,29 (20 %) and 235,71 (10 %) - never a cent past a total.
        self::assertEquals(
            ['20' => Money::cents(51_429), '10' => Money::cents(23_571)],
            PaymentByRate::split(Money::cents(75_000), ['20' => Money::cents(120_000), '10' => Money::cents(55_000)], ['20' => Money::cents(68_571), '10' => Money::cents(31_429)]),
        );
        // A rate already settled is left out.
        self::assertEquals(
            ['10' => Money::cents(55_000)],
            PaymentByRate::split(Money::cents(55_000), ['20' => Money::cents(120_000), '10' => Money::cents(55_000)], ['20' => Money::cents(120_000)]),
        );
    }

    public function testNothingToSplit(): void
    {
        self::assertSame([], PaymentByRate::split(Money::zero(), ['20' => Money::cents(120_000)]));
        self::assertSame([], PaymentByRate::split(Money::cents(100), []));
    }
}
