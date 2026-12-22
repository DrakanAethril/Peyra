<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Regulatory\RegulatorySnapshot;
use Brick\Math\BigDecimal;

/**
 * The law's employer complement in sickness, as numbers (L1226-1, D1226-1 to D1226-4): one year of seniority on the
 * absence's first day, seven days of waiting, a first period at 90 % and a second at two thirds of thirty days each,
 * ten days more per whole period of five years beyond the year required, ninety at most per period. Read from
 * `social.sick_pay.legal_durations` and the rates of `social.sick_pay.employer_complement`; no number in the code.
 */
final readonly class LegalSickPayTerms
{
    public const string RATES_KEY = 'social.sick_pay.employer_complement';

    public function __construct(
        public int $seniorityMonths,
        public int $waitingDays,
        public int $periodDays,
        public int $extensionDays,
        public int $extensionEveryMonths,
        public int $maxPeriodDays,
        /** The months before an arrest whose days indemnified count against its periods (D1226-4). */
        public int $rollingMonths,
        /** The rate of the first period, then of the second, as fractions. */
        public BigDecimal $firstRate,
        public BigDecimal $secondRate,
    ) {
    }

    public static function at(RegulatorySnapshot $snapshot): self
    {
        $durations = 'social.sick_pay.legal_durations';
        $rates = self::RATES_KEY;

        return new self(
            $snapshot->integer($durations, 'seniority_months'),
            $snapshot->integer($durations, 'waiting_days'),
            $snapshot->integer($durations, 'period_days'),
            $snapshot->integer($durations, 'extension_days'),
            $snapshot->integer($durations, 'extension_every_months'),
            $snapshot->integer($durations, 'max_period_days'),
            $snapshot->integer($durations, 'rolling_months'),
            $snapshot->rate($rates, 'first_period_rate'),
            $snapshot->rate($rates, 'second_period_rate'),
        );
    }

    /** The days of each period for a seniority in whole months (D1226-2), the same for both periods. */
    public function periodDaysFor(int $seniorityMonths): int
    {
        $extensions = intdiv(max(0, $seniorityMonths - $this->seniorityMonths), $this->extensionEveryMonths);

        return min($this->maxPeriodDays, $this->periodDays + $extensions * $this->extensionDays);
    }
}
