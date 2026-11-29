<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

/**
 * The dossier's dashboard as a screen reads it (step 5.7): the span compared, the current and the
 * previous window, their indicators and how each moved, and the months of the exercise for the
 * charts. `unavailable` says why there is nothing to read (no exercise at the dossier's date).
 */
final readonly class DashboardReading
{
    /**
     * @param list<Indicator>                                                                                  $current
     * @param list<Indicator>|null                                                                             $previous
     * @param list<array{window: DashboardWindow, sales: \App\Service\Shared\Money, cash: \App\Service\Shared\Money}> $months
     */
    public function __construct(
        public DashboardSpan $span,
        public ?string $unavailable,
        public ?DashboardWindow $window = null,
        public ?DashboardWindow $previousWindow = null,
        public array $current = [],
        public ?array $previous = null,
        public array $months = [],
        public ?TrendChart $salesChart = null,
        public ?TrendChart $cashChart = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return null === $this->unavailable;
    }

    public function previousOf(IndicatorKey $key): ?Indicator
    {
        foreach ($this->previous ?? [] as $indicator) {
            if ($indicator->key === $key) {
                return $indicator;
            }
        }

        return null;
    }

    public function changeOf(Indicator $indicator): ?IndicatorChange
    {
        return DashboardIndicators::change($indicator, $this->previousOf($indicator->key));
    }
}
