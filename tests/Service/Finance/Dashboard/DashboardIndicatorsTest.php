<?php

declare(strict_types=1);

namespace App\Tests\Service\Finance\Dashboard;

use App\Service\Finance\Dashboard\AccountFigures;
use App\Service\Finance\Dashboard\DashboardIndicators;
use App\Service\Finance\Dashboard\DashboardSpan;
use App\Service\Finance\Dashboard\DashboardWindows;
use App\Service\Finance\Dashboard\Indicator;
use App\Service\Finance\Dashboard\IndicatorKey;
use App\Service\Finance\Dashboard\TrendChart;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The dossier's dashboard (step 5.7), on figures written by hand: the amounts and the delays expected
 * are computed apart in the comments, never read from the code's output.
 */
final class DashboardIndicatorsTest extends TestCase
{
    public function testTheIndicatorsOfAMonth(): void
    {
        $indicators = self::byKey(DashboardIndicators::compute($this->march(), 31, BigDecimal::of('20')));

        // 30 000 + 6 000 − 1 000 (RRR accordés, 709)
        self::assertSame(3_500_000, self::cents($indicators[IndicatorKey::Sales->value]));
        // 35 000 − (12 000 − 1 500 − 500); 604, 606, 613 and 622 are not consumed purchases
        self::assertSame(2_500_000, self::cents($indicators[IndicatorKey::Margin->value]));
        // 14 200,50 − 2 000 (519) + 300 (531)
        self::assertSame(1_250_050, self::cents($indicators[IndicatorKey::Cash->value]));
        // 21 000 + 500 + 1 000; 4191 (advances received) is not a receivable
        self::assertSame(2_250_000, self::cents($indicators[IndicatorKey::Receivables->value]));
        // 9 900 + 1 980
        self::assertSame(1_188_000, self::cents($indicators[IndicatorKey::Payables->value]));
        // 8 000 + 3 500
        self::assertSame(1_150_000, self::cents($indicators[IndicatorKey::Payroll->value]));
        // 22 500 / (35 000 × 1,2) × 31 = 16,61 → 17
        self::assertSame(17, $indicators[IndicatorKey::CustomerDays->value]->value);
        // purchases 12 000 − 500 + 2 000 + 800 + 1 200 + 1 000 = 16 500; 11 880 / 19 800 × 31 = 18,6 → 19
        self::assertSame(19, $indicators[IndicatorKey::SupplierDays->value]->value);
    }

    public function testNoDelayWithoutSalesNorWithoutARate(): void
    {
        $empty = new AccountFigures([], [['411000', Money::cents(100_00)]]);
        $indicators = self::byKey(DashboardIndicators::compute($empty, 30, BigDecimal::of('20')));
        self::assertNull($indicators[IndicatorKey::CustomerDays->value]->value);
        self::assertSame('pas de chiffre d’affaires sur la période', $indicators[IndicatorKey::CustomerDays->value]->missing);

        $noRate = self::byKey(DashboardIndicators::compute($this->march(), 31, null));
        self::assertNull($noRate[IndicatorKey::SupplierDays->value]->value);
    }

    public function testTheChangeFromThePreviousWindow(): void
    {
        $change = DashboardIndicators::change(new Indicator(IndicatorKey::Sales, Money::cents(3_500_000)), new Indicator(IndicatorKey::Sales, Money::cents(2_800_000)));
        self::assertNotNull($change);
        self::assertEquals(Money::cents(700_000), $change->difference);
        self::assertSame('25.0', (string) $change->percent);

        $days = DashboardIndicators::change(new Indicator(IndicatorKey::CustomerDays, 17), new Indicator(IndicatorKey::CustomerDays, 20));
        self::assertNotNull($days);
        self::assertSame(-3, $days->difference);
        self::assertSame('-15.0', (string) $days->percent);

        $fromZero = DashboardIndicators::change(new Indicator(IndicatorKey::Payroll, Money::cents(100)), new Indicator(IndicatorKey::Payroll, Money::zero()));
        self::assertNull($fromZero?->percent);
        self::assertNull(DashboardIndicators::change(new Indicator(IndicatorKey::Sales, Money::zero()), null));
    }

    public function testTheWindowsOfTheThreeSpans(): void
    {
        $exercises = [[new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31')], [new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')]];
        $date = new \DateTimeImmutable('2026-03-31');

        [$month, $before] = DashboardWindows::of($date, DashboardSpan::Month, $exercises) ?? self::fail('An exercise holds the date.');
        self::assertSame(['2026-03-01', '2026-03-31', 'Mars 2026', 31], [$month->from->format('Y-m-d'), $month->to->format('Y-m-d'), $month->label, $month->days()]);
        self::assertNotNull($before);
        self::assertSame(['2026-02-01', '2026-02-28', 'Février 2026', 28], [$before->from->format('Y-m-d'), $before->to->format('Y-m-d'), $before->label, $before->days()]);

        [$quarter, $before] = DashboardWindows::of($date, DashboardSpan::Quarter, $exercises) ?? self::fail('An exercise holds the date.');
        self::assertSame(['2026-01-01', '2026-03-31', '1er trimestre 2026'], [$quarter->from->format('Y-m-d'), $quarter->to->format('Y-m-d'), $quarter->label]);
        self::assertNotNull($before);
        self::assertSame(['2025-10-01', '2025-12-31', '4e trimestre 2025', '2025-01-01'], [$before->from->format('Y-m-d'), $before->to->format('Y-m-d'), $before->label, $before->exerciseStart->format('Y-m-d')]);

        [$exercise, $before] = DashboardWindows::of($date, DashboardSpan::Exercise, $exercises) ?? self::fail('An exercise holds the date.');
        self::assertSame(['2026-01-01', '2026-03-31', 90], [$exercise->from->format('Y-m-d'), $exercise->to->format('Y-m-d'), $exercise->days()]);
        self::assertNotNull($before);
        self::assertSame(['2025-01-01', '2025-03-31'], [$before->from->format('Y-m-d'), $before->to->format('Y-m-d')]);

        [$partial] = DashboardWindows::of(new \DateTimeImmutable('2026-04-10'), DashboardSpan::Month, $exercises) ?? self::fail('An exercise holds the date.');
        self::assertSame(['Avril 2026 au 10/04/2026', 10], [$partial->label, $partial->days()]);
    }

    public function testAWindowStaysInsideItsExercise(): void
    {
        $exercises = [[new \DateTimeImmutable('2026-02-15'), new \DateTimeImmutable('2027-02-14')]];

        [$month, $before] = DashboardWindows::of(new \DateTimeImmutable('2026-02-20'), DashboardSpan::Month, $exercises) ?? self::fail('An exercise holds the date.');
        self::assertSame(['2026-02-15', '2026-02-20', 6], [$month->from->format('Y-m-d'), $month->to->format('Y-m-d'), $month->days()]);
        self::assertNull($before);
        self::assertNull(DashboardWindows::of(new \DateTimeImmutable('2026-01-10'), DashboardSpan::Month, $exercises));

        $months = DashboardWindows::months(new \DateTimeImmutable('2026-04-10'), $exercises);
        self::assertSame(
            [['2026-02-15', '2026-02-28'], ['2026-03-01', '2026-03-31'], ['2026-04-01', '2026-04-10']],
            array_map(static fn ($window): array => [$window->from->format('Y-m-d'), $window->to->format('Y-m-d')], $months),
        );
    }

    public function testTheBarsGoThroughZero(): void
    {
        $chart = TrendChart::bars([
            ['label' => 'janv.', 'value' => Money::cents(100_000)],
            ['label' => 'févr.', 'value' => Money::cents(250_000)],
            ['label' => 'mars', 'value' => Money::cents(-50_000)],
        ], 'résumé');

        // −500 to 2 500 €: a step of 1 000, the axis from −1 000 to 3 000 over 140 units, zero at 152 − 35
        self::assertSame(["−\u{a0}1 000", '0', '1 000', '2 000', '3 000'], array_map(static fn (array $tick): string => str_replace("\u{202F}", ' ', $tick['label']), $chart->yTicks));
        self::assertSame('117.0', $chart->zero);
        self::assertSame('32.0', $chart->barWidth);
        // slots of 404 / 3 units, a bar centred in each
        self::assertSame(['131.3', '266.0', '400.7'], array_column($chart->points, 'x'));
        self::assertSame(['82.0', '35.0'], [$chart->points[0]['top'], $chart->points[0]['height']]);
        self::assertSame(['29.5', '87.5'], [$chart->points[1]['top'], $chart->points[1]['height']]);
        self::assertSame(['117.0', '17.5'], [$chart->points[2]['top'], $chart->points[2]['height']]);
        self::assertSame('M131.3 82.0 L266.0 29.5 L400.7 134.5', $chart->path);
    }

    private function march(): AccountFigures
    {
        return new AccountFigures(
            [
                ['701000', Money::cents(-3_000_000)], ['706000', Money::cents(-600_000)], ['709000', Money::cents(100_000)],
                ['601000', Money::cents(1_200_000)], ['603100', Money::cents(-150_000)], ['609100', Money::cents(-50_000)],
                ['604000', Money::cents(200_000)], ['606100', Money::cents(80_000)], ['613200', Money::cents(120_000)], ['622600', Money::cents(100_000)],
                ['641000', Money::cents(800_000)], ['645100', Money::cents(350_000)],
            ],
            [
                ['512000', Money::cents(1_420_050)], ['519000', Money::cents(-200_000)], ['531000', Money::cents(30_000)],
                ['411000', Money::cents(2_100_000)], ['419100', Money::cents(-100_000)], ['416000', Money::cents(50_000)], ['418100', Money::cents(100_000)],
                ['401000', Money::cents(-990_000)], ['408100', Money::cents(-198_000)],
            ],
        );
    }

    /**
     * @param list<Indicator> $indicators
     *
     * @return array<string, Indicator>
     */
    private static function byKey(array $indicators): array
    {
        $byKey = [];
        foreach ($indicators as $indicator) {
            $byKey[$indicator->key->value] = $indicator;
        }

        return $byKey;
    }

    private static function cents(Indicator $indicator): int
    {
        self::assertInstanceOf(Money::class, $indicator->value);

        return $indicator->value->cents;
    }
}
