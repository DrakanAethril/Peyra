<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Enum\Analytics\ForecastBasis;
use App\Service\Analytics\Budgets\BudgetRefused;
use App\Service\Analytics\Budgets\ForecastInput;
use App\Service\Analytics\Budgets\SalesForecast;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The sales forecast on cases written by hand (lot 5, step 5.3): every expected figure below was
 * worked out on paper, not copied from the code's output.
 */
final class SalesForecastTest extends TestCase
{
    /**
     * The textbook quarterly series over three years (n = 12):
     *   120 150 90 160 | 130 170 100 180 | 150 180 110 200.
     *   Σt = 78, Σy = 1 740, Σty = 1 330 + 3 810 + 6 760 = 11 900, Σt² = 650; t̄ = 6,5, ȳ = 145.
     *   a = (11 900 − 12 × 6,5 × 145) ÷ (650 − 12 × 42,25) = 590 ÷ 143 = 4,1259… → 4,13;
     *   b = 145 − 4,1259… × 6,5 = 118,1818… → 118,18. Trend of rank 1: 122,31; of rank 12: 167,74.
     *   Ratios to the trend, season 1: 120 ÷ 122,31, 130 ÷ 138,83, 150 ÷ 155,35, mean 0,96102…;
     *   the four means add up to 3,99972…, so the corrected coefficients are 0,96, 1,17, 0,68, 1,19.
     *   Forecasts of year 4: trend 171,87 × 0,96 = 165,00; 176,00 × 1,17 = 205,92;
     *   180,13 × 0,68 = 122,4884 → 122,49; 184,26 × 1,19 = 219,2694 → 219,27.
     */
    public function testQuarterlySeriesWithRatiosToTheTrend(): void
    {
        $result = SalesForecast::compute(self::input(ForecastBasis::Trend));

        self::assertSame(['78', '1740', '11900', '650'], [(string) $result->sumT, (string) $result->sumY, (string) $result->sumTY, (string) $result->sumT2]);
        self::assertSame(['4.13', '118.18'], [(string) $result->a, (string) $result->b]);
        self::assertSame('122.31', (string) $result->rows[0]->trend);
        self::assertSame('167.74', (string) $result->rows[11]->trend);
        self::assertSame('T1 2023', $result->rows[0]->label);
        self::assertSame('0.9610', (string) $result->rawCoefficients[1]->toScale(4, \Brick\Math\RoundingMode::HalfUp));
        self::assertSame(['0.96', '1.17', '0.68', '1.19'], array_map('strval', array_values($result->coefficients)));
        self::assertSame(['T1 2026', 'T4 2026'], [$result->forecasts[0]->label, $result->forecasts[3]->label]);
        self::assertSame(['165.00', '205.92', '122.49', '219.27'], array_map(static fn ($point): string => (string) $point->forecast, $result->forecasts));
        self::assertSame(['171.87', '184.26'], [(string) $result->forecasts[0]->trend, (string) $result->forecasts[3]->trend]);

        $cells = $result->cells();
        self::assertSame(413, $cells['forecast.a']->cents);
        self::assertSame(11_818, $cells['forecast.b']->cents);
        self::assertSame(96, $cells['forecast.cs.1']->cents);
        self::assertSame(21_927, $cells['forecast.f.16']->cents);
        self::assertArrayHasKey('forecast.mm.3', $cells);
    }

    /**
     * The same series against its centred moving averages of order 4:
     *   rank 3: (120 ÷ 2 + 150 + 90 + 160 + 130 ÷ 2) ÷ 4 = 525 ÷ 4 = 131,25; rank 4: 135,00;
     *   rank 5: 138,75 … rank 10: 157,50 - ranks 3 to 10 only.
     *   Season 1: 130 ÷ 138,75 = 0,93694, 150 ÷ 153,75 = 0,97561, mean 0,95627…;
     *   the means add up to 3,99367…, corrected: 0,96, 1,17, 0,68, 1,19 - the forecasts as above.
     */
    public function testQuarterlySeriesWithRatiosToTheMovingAverages(): void
    {
        $result = SalesForecast::compute(self::input(ForecastBasis::MovingAverage));

        self::assertNull($result->rows[1]->movingAverage);
        self::assertSame('131.25', (string) $result->rows[2]->movingAverage);
        self::assertSame('135.00', (string) $result->rows[3]->movingAverage);
        self::assertSame('138.75', (string) $result->rows[4]->movingAverage);
        self::assertSame('157.50', (string) $result->rows[9]->movingAverage);
        self::assertNull($result->rows[10]->movingAverage);
        self::assertNull($result->rows[0]->ratio);
        self::assertSame('0.9563', (string) $result->rawCoefficients[1]->toScale(4, \Brick\Math\RoundingMode::HalfUp));
        self::assertSame(['0.96', '1.17', '0.68', '1.19'], array_map('strval', array_values($result->coefficients)));
        self::assertSame('165.00', (string) $result->forecasts[0]->forecast);
    }

    /**
     * A yearly series, no seasonality: 200, 230, 250, 290, 310 (2021 to 2025).
     *   Σt = 15, Σy = 1 280, Σty = 200 + 460 + 750 + 1 160 + 1 550 = 4 120, Σt² = 55; t̄ = 3, ȳ = 256.
     *   a = (4 120 − 5 × 3 × 256) ÷ (55 − 45) = 280 ÷ 10 = 28; b = 256 − 84 = 172.
     *   2026 (rank 6): 28 × 6 + 172 = 340,00; 2027: 368,00.
     */
    public function testYearlySeries(): void
    {
        $result = SalesForecast::compute(new ForecastInput(2021, 1, ForecastBasis::Trend, self::numbers('200 230 250 290 310'), 2));

        self::assertSame(['28.00', '172.00'], [(string) $result->a, (string) $result->b]);
        self::assertSame(['2026', '2027'], [$result->forecasts[0]->label, $result->forecasts[1]->label]);
        self::assertSame(['340.00', '368.00'], [(string) $result->forecasts[0]->forecast, (string) $result->forecasts[1]->forecast]);
        self::assertSame('1.00', (string) $result->coefficients[1]);
        self::assertArrayNotHasKey('forecast.cs.1', $result->cells());
    }

    public function testRefusals(): void
    {
        foreach ([
            [new ForecastInput(2023, 4, ForecastBasis::Trend, self::numbers('100'), 4), 'au moins deux observations'],
            [new ForecastInput(2023, 4, ForecastBasis::Trend, self::numbers('100 120 90'), 4), 'une observation au moins par saison'],
            [new ForecastInput(2023, 4, ForecastBasis::MovingAverage, self::numbers('1 2 3 4 5 6 7'), 4), '8 observations au moins'],
            [new ForecastInput(2023, 3, ForecastBasis::Trend, self::numbers('1 2 3 4 5 6'), 3), '1, 2, 4 ou 12'],
            [new ForecastInput(2023, 2, ForecastBasis::Trend, self::numbers('100 -300 10 -500'), 2), 'n’est pas positive'],
        ] as [$input, $sentence]) {
            try {
                SalesForecast::compute($input);
                self::fail('Refused: '.$sentence);
            } catch (BudgetRefused $refused) {
                self::assertStringContainsString($sentence, $refused->getMessage());
            }
        }
    }

    private static function input(ForecastBasis $basis): ForecastInput
    {
        return new ForecastInput(2023, 4, $basis, self::numbers('120 150 90 160 130 170 100 180 150 180 110 200'), 4);
    }

    /** @return list<BigDecimal> */
    private static function numbers(string $text): array
    {
        return array_map(static fn (string $value): BigDecimal => BigDecimal::of($value), explode(' ', $text));
    }
}
