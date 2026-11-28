<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Analytics\AnalyticSection;
use App\Service\Shared\Money;

/** A section of the analytic balance: its lines by account, and their totals. */
final readonly class AnalyticBalanceSection
{
    /** @param list<AnalyticBalanceLine> $lines */
    public function __construct(
        public AnalyticSection $section,
        public array $lines,
    ) {
    }

    public function total(): AnalyticBalanceLine
    {
        return new AnalyticBalanceLine(
            null,
            'Total '.$this->section->getCode(),
            Money::sum(array_map(static fn (AnalyticBalanceLine $line): Money => $line->charges, $this->lines)),
            Money::sum(array_map(static fn (AnalyticBalanceLine $line): Money => $line->products, $this->lines)),
        );
    }
}
