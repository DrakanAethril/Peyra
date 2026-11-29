<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * A chart of the dashboard (step 5.7; design-ui.md § 4.17), drawn by the server: one amount per month,
 * as bars (a flow over each month: the chiffre d'affaires) or as a line (a stock at each month's
 * end: the cash). A pure function of the values: coordinates in the SVG's user units (480 × 180), one
 * decimal; the vertical axis in whole euros, always through zero, its step 1, 2, 2,5 or 5 times a
 * power of ten; the table of the values beneath, and the sentence that sums the reading up.
 */
final readonly class TrendChart
{
    public const int WIDTH = 480;
    public const int HEIGHT = 180;
    public const int LEFT = 64;
    public const int RIGHT = 12;
    public const int TOP = 12;
    public const int BOTTOM = 28;
    private const int MAX_BAR = 32;

    /**
     * @param list<array{y: string, label: string}>                                                        $yTicks
     * @param list<array{x: string, y: string, top: string, height: string, label: string, value: Money}> $points
     */
    private function __construct(
        public bool $bars,
        public array $yTicks,
        public string $zero,
        public string $barWidth,
        public array $points,
        public string $path,
        public string $summary,
    ) {
    }

    /** @param list<array{label: string, value: Money}> $values one per month, in order */
    public static function bars(array $values, string $summary): self
    {
        return self::draw(true, $values, $summary);
    }

    /** @param list<array{label: string, value: Money}> $values */
    public static function line(array $values, string $summary): self
    {
        return self::draw(false, $values, $summary);
    }

    /** @param list<array{label: string, value: Money}> $values */
    private static function draw(bool $bars, array $values, string $summary): self
    {
        $cents = array_map(static fn (array $value): int => $value['value']->cents, $values);
        $low = min(0, ...($cents ?: [0]));
        $high = max(0, ...($cents ?: [0]));
        $step = self::step(intdiv($high - $low, 100) + 1);
        $bottom = -self::up(intdiv(-$low + 99, 100), $step);
        $top = self::up(intdiv($high + 99, 100), $step);
        if ($top === $bottom) {
            $top = $step;
        }

        $plotHeight = self::HEIGHT - self::TOP - self::BOTTOM;
        $y = static fn (BigRational $euros): BigRational => BigRational::of(self::HEIGHT - self::BOTTOM)->minus($euros->minus($bottom)->dividedBy($top - $bottom)->multipliedBy($plotHeight));
        $yTicks = [];
        for ($value = $bottom; $value <= $top; $value += $step) {
            $yTicks[] = ['y' => self::coordinate($y(BigRational::of($value))), 'label' => FrenchFormat::wholeEuros($value)];
        }

        $count = max(1, \count($values));
        $slot = BigRational::of(self::WIDTH - self::LEFT - self::RIGHT)->dividedBy($count);
        $width = $slot->minus(2)->isGreaterThan(self::MAX_BAR) ? BigRational::of(self::MAX_BAR) : $slot->minus(2);
        $zero = $y(BigRational::zero());
        $points = [];
        $path = [];
        foreach ($values as $i => $value) {
            $x = $slot->multipliedBy($i)->plus($slot->dividedBy(2))->plus(self::LEFT);
            $at = $y(BigRational::of($value['value']->cents)->dividedBy(100));
            $points[] = [
                'x' => self::coordinate($x),
                'y' => self::coordinate($at),
                'top' => self::coordinate($at->isLessThan($zero) ? $at : $zero),
                'height' => self::coordinate($at->minus($zero)->abs()),
                'label' => $value['label'],
                'value' => $value['value'],
            ];
            $path[] = (0 === $i ? 'M' : 'L').self::coordinate($x).' '.self::coordinate($at);
        }

        return new self($bars, $yTicks, self::coordinate($zero), self::coordinate($width), $points, implode(' ', $path), $summary);
    }

    /** The step of an axis spanning `$euros`: the first of 1, 2, 2,5 and 5 times a power of ten giving at most four intervals. */
    private static function step(int $euros): int
    {
        for ($power = 1; ; $power *= 10) {
            foreach ([10, 20, 25, 50] as $mantissa) {
                $step = intdiv($mantissa * $power, 10);
                if ($step > 0 && $step * 4 >= $euros) {
                    return $step;
                }
            }
        }
    }

    /** The next multiple of the step at or above a positive number of euros. */
    private static function up(int $euros, int $step): int
    {
        return intdiv($euros + $step - 1, $step) * $step;
    }

    private static function coordinate(BigRational $value): string
    {
        return (string) $value->toScale(1, RoundingMode::HalfUp);
    }
}
