<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\ForecastBasis;
use App\Service\Shared\FrenchFormat;
use Brick\Math\BigDecimal;

/**
 * What a sales forecast is calculated from (lot 5, step 5.3): the observed sales in order, the
 * first of them in season 1 of `firstYear`, `seasons` a year (1: yearly, 2: semesters, 4:
 * quarters, 12: months), what the seasonal coefficients are worked out against, and how many
 * periods to forecast after the last observation.
 */
final readonly class ForecastInput
{
    /** @param list<BigDecimal> $observations */
    public function __construct(
        public int $firstYear,
        public int $seasons,
        public ForecastBasis $basis,
        public array $observations,
        public int $horizon,
    ) {
    }

    /** « T3 2024 », « S1 2025 », « mars 2026 », « 2023 »: the period of rank t (from 1). */
    public function label(int $t): string
    {
        $year = $this->firstYear + intdiv($t - 1, $this->seasons);

        return match ($this->seasons) {
            1 => (string) $year,
            2 => 'S'.$this->season($t).' '.$year,
            4 => 'T'.$this->season($t).' '.$year,
            default => FrenchFormat::period(new \DateTimeImmutable(\sprintf('%d-%02d-01', $year, $this->season($t)))),
        };
    }

    /** The season of rank t, from 1. */
    public function season(int $t): int
    {
        return ($t - 1) % $this->seasons + 1;
    }

    /** « Trimestre 2 », « Semestre 1 », « mars ». */
    public function seasonLabel(int $season): string
    {
        return match ($this->seasons) {
            2 => 'Semestre '.$season,
            4 => 'Trimestre '.$season,
            default => explode(' ', FrenchFormat::period(new \DateTimeImmutable(\sprintf('2000-%02d-01', $season))))[0],
        };
    }
}
