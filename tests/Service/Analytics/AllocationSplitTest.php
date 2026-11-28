<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\Service\Analytics\AllocationSplit;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/** A line shared out at rates, to the cent, by largest remainders (step 5.1). */
final class AllocationSplitTest extends TestCase
{
    public function testAnAxisAtOneHundredGivesTheLineBackExactly(): void
    {
        // 1 000,00 at 80 / 5 / 15: 800,00 + 50,00 + 150,00.
        self::assertSame([80_000, 5_000, 15_000], self::split(100_000, ['80', '5', '15']));
        // 100,00 at 33,3333 / 33,3333 / 33,3334: 3 333,33 + 3 333,33 + 3 333,34 cents, the cent left
        // to the largest remainder, the third.
        self::assertSame([3_333, 3_333, 3_334], self::split(10_000, ['33.3333', '33.3333', '33.3334']));
        // 0,05 at 50 / 50: 2,5 and 2,5 cents, the odd cent to the first.
        self::assertSame([3, 2], self::split(5, ['50', '50']));
        // 2 622,00 at 100 %.
        self::assertSame([262_200], self::split(262_200, ['100']));
    }

    public function testAPartialAxisRoundsItsTotalOnce(): void
    {
        // 999,99 at 60 %: 599,994 → 599,99.
        self::assertSame([59_999], self::split(99_999, ['60']));
        // 10,01 at 12,5 + 12,5 = 25 %: 2,5025 → 2,50, i.e. 1,25125 each → 1,25 + 1,25.
        self::assertSame([125, 125], self::split(1_001, ['12.5', '12.5']));
        // 0,07 at 30 + 30 = 60 %: 4,2 → 4 cents, 2,1 each → 2 + 2.
        self::assertSame([2, 2], self::split(7, ['30', '30']));
    }

    /**
     * @param list<string> $rates
     *
     * @return list<int>
     */
    private static function split(int $cents, array $rates): array
    {
        return array_map(static fn (Money $m): int => $m->cents, AllocationSplit::split(Money::cents($cents), array_map(BigDecimal::of(...), $rates)));
    }
}
