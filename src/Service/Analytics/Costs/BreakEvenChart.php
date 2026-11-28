<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The chart of the seuil de rentabilité (lot 5, step 5.2b; design-ui.md § 4.17), drawn by the
 * server: chiffre d'affaires on the horizontal axis, amounts on the vertical one, both from zero;
 * the marge sur coût variable from the origin (series 1, solid) and the fixed charges (series 2,
 * dashed) crossing at the threshold, the chiffre d'affaires of the period marked. A pure function
 * of the calculated study: coordinates in the SVG's user units (720 × 280), one decimal, and the
 * table of the values the figure reads. No threshold, no chart.
 */
final readonly class BreakEvenChart
{
    public const int WIDTH = 720;
    public const int HEIGHT = 280;
    private const int LEFT = 64;
    private const int RIGHT = 120;
    private const int TOP = 16;
    private const int BOTTOM = 36;

    /**
     * @param list<array{x: string, label: string}>                                $xTicks
     * @param list<array{y: string, label: string}>                                $yTicks
     * @param array{x1: string, y1: string, x2: string, y2: string}                $margin
     * @param array{x1: string, y1: string, x2: string, y2: string}                $fixed
     * @param array{x: string, y: string}                                          $threshold
     * @param array{x: string, top: string}                                        $sales
     * @param list<array{label: string, sales: Money, margin: Money, fixed: Money}> $rows
     */
    private function __construct(
        public int $xMax,
        public int $yMax,
        public array $xTicks,
        public array $yTicks,
        public array $margin,
        public array $fixed,
        public array $threshold,
        public array $sales,
        public array $rows,
        public string $summary,
    ) {
    }

    public static function of(PartialCostResult $result): ?self
    {
        $threshold = $result->threshold;
        if (null === $threshold || !$result->sales->isPositive()) {
            return null;
        }
        $rate = BigRational::of($result->margin->cents)->dividedBy($result->sales->cents);
        $widest = max($result->sales->cents, $threshold->cents);
        [$xMax, $xStep] = self::scale(BigRational::of($widest)->multipliedBy('1.2')->dividedBy(100), 6);
        $highest = max($result->fixedTotal->cents, BigRational::of($xMax * 100)->multipliedBy($rate)->toScale(0, RoundingMode::Up)->toInt());
        [$yMax, $yStep] = self::scale(BigRational::of($highest)->dividedBy(100), 5);

        $x = static fn (BigRational $euros): string => self::coordinate(BigRational::of(self::LEFT)->plus($euros->dividedBy($xMax)->multipliedBy(self::WIDTH - self::LEFT - self::RIGHT)));
        $y = static fn (BigRational $euros): string => self::coordinate(BigRational::of(self::HEIGHT - self::BOTTOM)->minus($euros->dividedBy($yMax)->multipliedBy(self::HEIGHT - self::TOP - self::BOTTOM)));
        $euros = static fn (Money $amount): BigRational => BigRational::of($amount->cents)->dividedBy(100);

        $xTicks = [];
        for ($value = 0; $value <= $xMax; $value += $xStep) {
            $xTicks[] = ['x' => $x(BigRational::of($value)), 'label' => FrenchFormat::wholeEuros($value)];
        }
        $yTicks = [];
        for ($value = 0; $value <= $yMax; $value += $yStep) {
            $yTicks[] = ['y' => $y(BigRational::of($value)), 'label' => FrenchFormat::wholeEuros($value)];
        }
        $fixed = $euros($result->fixedTotal);
        $atThreshold = static fn (Money $sales): Money => CostRounding::cents($euros($sales)->multipliedBy($rate));

        return new self(
            $xMax,
            $yMax,
            $xTicks,
            $yTicks,
            ['x1' => $x(BigRational::zero()), 'y1' => $y(BigRational::zero()), 'x2' => $x(BigRational::of($xMax)), 'y2' => $y(BigRational::of($xMax)->multipliedBy($rate))],
            ['x1' => $x(BigRational::zero()), 'y1' => $y($fixed), 'x2' => $x(BigRational::of($xMax)), 'y2' => $y($fixed)],
            ['x' => $x($euros($threshold)), 'y' => $y($fixed)],
            ['x' => $x($euros($result->sales)), 'top' => self::coordinate(BigRational::of(self::TOP))],
            [
                ['label' => 'Seuil de rentabilité', 'sales' => $threshold, 'margin' => $atThreshold($threshold), 'fixed' => $result->fixedTotal],
                ['label' => 'Chiffre d’affaires de la période', 'sales' => $result->sales, 'margin' => $result->margin, 'fixed' => $result->fixedTotal],
            ],
            \sprintf(
                'La marge sur coût variable, %s %% du chiffre d’affaires, couvre les charges fixes de %s € à partir de %s € de chiffre d’affaires ; la période en réalise %s €.',
                FrenchFormat::number($result->rate ?? '0'),
                FrenchFormat::amount($result->fixedTotal),
                FrenchFormat::amount($threshold),
                FrenchFormat::amount($result->sales),
            ),
        );
    }

    /** The width of the plotting area, for the labels at the end of the lines. */
    public static function plotRight(): int
    {
        return self::WIDTH - self::RIGHT;
    }

    /**
     * The top of an axis in whole euros and its step: the step the first of 1, 2, 2,5 and 5 times a
     * power of ten that gives at most `$ticks` intervals, the top the next multiple of it.
     *
     * @return array{0: int, 1: int}
     */
    private static function scale(BigRational $euros, int $ticks): array
    {
        $raw = $euros->dividedBy($ticks);
        $power = 1;
        while (true) {
            foreach ([10, 20, 25, 50] as $mantissa) {
                $step = intdiv($mantissa * $power, 10);
                if ($step > 0 && !$raw->isGreaterThan($step)) {
                    return [$euros->dividedBy($step)->toScale(0, RoundingMode::Up)->toInt() * $step, $step];
                }
            }
            $power *= 10;
        }
    }

    private static function coordinate(BigRational $value): string
    {
        return (string) $value->toScale(1, RoundingMode::HalfUp);
    }
}
