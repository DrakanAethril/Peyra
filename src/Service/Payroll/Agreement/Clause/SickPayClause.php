<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Enum\Payroll\SickLeaveNature;
use Brick\Math\BigDecimal;

/**
 * `sick_pay`: base `gross` over twelve rolling months (3222) or `net_guarantee` over the calendar year (787, art. 7.3:
 * PayslipNetGuarantee, step 9B.4); per category, or for all of them alike, a waiting period - calendar days, or
 * the days usually worked when the clause says so (`carence_counted_in: worked_days`: 3222's art. 35, « à partir du
 * 4e jour habituellement travaillé », step 9A.16) -, an optional cap of days over the same window, and bands of
 * seniority each giving its periods.
 *
 * 2216 (steps 9E.1 and 9E.6): the net - or a share of it, by period - over twelve rolling months, a waiting period lifted in the
 * cases `no_carence_when` names, a shorter seniority and extra days for a work accident.
 *
 * @phpstan-type SickPayPeriod array{days: int, rate: BigDecimal}
 * @phpstan-type SickPayBand array{fromYears: int, toYears: int|null, periods: list<SickPayPeriod>, workAccidentExtraDays?: int}
 * @phpstan-type SickPayCategory array{carenceDays: int, carenceWorkedDays: bool, carenceIncluded: bool, capDays12Months: int|null, bands: list<SickPayBand>}
 */
final readonly class SickPayClause
{
    /**
     * The path a conventional sick pay rubrique names its period by (step 9A.9a): 1221 the first, 1226 the second -
     * their rate is the clause's for the employee's category and band.
     */
    public const array PERIOD_PATHS = ['first_period' => 1, 'second_period' => 2];

    /** How the waiting days are counted: calendar days (the default when the clause says nothing), or days usually worked. */
    public const array CARENCE_COUNTS = ['calendar_days', 'worked_days'];

    public const string GROSS = 'gross';
    /** The complement that gives the employee the net they would have received. */
    public const string NET_GUARANTEE = 'net_guarantee';
    /** The window that starts on 1 January, in place of rolling months. */
    public const string CALENDAR_YEAR = 'calendar_year';
    /** The key of `by_category` whose terms hold for every category. */
    public const string ALL_CATEGORIES = 'all';
    /** The cases a clause may lift the waiting period in. */
    public const array CARENCE_LIFTED = ['hospitalisation', 'absence_over_2_months', 'work_accident'];

    /**
     * @param list<string>                   $deduct     « ijss », « provident »
     * @param int|null                       $rollingMonths null: the calendar year
     * @param list<string>                   $carenceLifted among CARENCE_LIFTED
     * @param array<string, SickPayCategory> $byCategory by category code, or « all » alone; `carenceIncluded`: a period's days count the waiting days; a rate is a fraction (1 for 100 %)
     */
    public function __construct(
        public int $seniorityMonths,
        public string $base,
        public array $deduct,
        public ?int $rollingMonths,
        public array $byCategory,
        public ?int $providentTakesOverOnDay = null,
        public array $carenceLifted = [],
        /** The seniority of a work accident, when the text sets one of its own. */
        public ?int $workAccidentSeniorityMonths = null,
    ) {
    }

    /** Whether what the arrest comes from changes what the clause pays: the « Absences » card then asks it. */
    public function readsTheNature(): bool
    {
        return [] !== $this->carenceLifted || null !== $this->workAccidentSeniorityMonths;
    }

    /** Whether the waiting period of that arrest falls: for its nature, or because it lasts more than two months. */
    public function liftsCarence(SickLeaveNature $nature, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): bool
    {
        return \in_array($nature->value, $this->carenceLifted, true) || $this->liftsForItsLength($nature, $firstDay, $lastDay);
    }

    /** Whether its length alone lifts it: known once the arrest is prolonged, when the first month's payslip has already waited. */
    public function liftsForItsLength(SickLeaveNature $nature, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): bool
    {
        return !\in_array($nature->value, $this->carenceLifted, true)
            && \in_array('absence_over_2_months', $this->carenceLifted, true) && $lastDay >= $firstDay->modify('+2 months');
    }

    public function guaranteesNet(): bool
    {
        return self::NET_GUARANTEE === $this->base;
    }

    public function isCalendarYear(): bool
    {
        return null === $this->rollingMonths;
    }

    /** The first day whose indemnified days count for an arrest: the rolling months before it, or its 1 January. */
    public function countedSince(\DateTimeImmutable $firstDay): \DateTimeImmutable
    {
        return null === $this->rollingMonths ? $firstDay->modify('first day of January this year') : $firstDay->modify(\sprintf('-%d months', $this->rollingMonths));
    }

    /** @return SickPayCategory|null the terms of a category, null without one or when the clause leaves it out */
    public function termsOf(?string $category): ?array
    {
        return null === $category ? null : ($this->byCategory[$category] ?? $this->byCategory[self::ALL_CATEGORIES] ?? null);
    }

    /** The period a rubrique's path names (1 the first, 2 the second), null for any other path. */
    public static function periodOfPath(?string $path): ?int
    {
        return self::PERIOD_PATHS[$path ?? ''] ?? null;
    }

    /**
     * The periods of the band a category's employee is in after so many whole months of seniority - days and rate of
     * each -, empty without the clause's seniority, the category or a band. A work accident takes the seniority the clause
     * sets it: under the first band's years, it is that band's (2216 counts « de 1 à 5 ans » and asks one month); its extra
     * days lengthen the first period, the one at the whole net.
     *
     * @return list<SickPayPeriod>
     */
    public function periodsFor(?string $category, int $seniorityMonths, SickLeaveNature $nature = SickLeaveNature::Illness): array
    {
        $terms = $this->termsOf($category);
        $accident = SickLeaveNature::WorkAccident === $nature;
        $ownSeniority = $accident ? $this->workAccidentSeniorityMonths : null;
        if (null === $terms || $seniorityMonths < ($ownSeniority ?? $this->seniorityMonths)) {
            return [];
        }
        $years = intdiv($seniorityMonths, 12);
        if (null !== $ownSeniority) {
            $years = max($years, $terms['bands'][0]['fromYears'] ?? 0);
        }
        foreach ($terms['bands'] as $band) {
            if ($years >= $band['fromYears'] && (null === $band['toYears'] || $years < $band['toYears'])) {
                $periods = $band['periods'];
                if ($accident && isset($periods[0], $band['workAccidentExtraDays'])) {
                    $periods[0]['days'] += $band['workAccidentExtraDays'];
                }

                return $periods;
            }
        }

        return [];
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $byCategory = [];
        foreach (ClauseValue::map($fields['by_category']) as $category => $node) {
            $terms = ClauseValue::map($node);
            $byCategory[$category] = [
                'carenceDays' => ClauseValue::integer($terms['carence_days']),
                'carenceWorkedDays' => 'worked_days' === ($terms['carence_counted_in'] ?? 'calendar_days'),
                'carenceIncluded' => isset($terms['carence_included']) && ClauseValue::boolean($terms['carence_included']),
                'capDays12Months' => isset($terms['cap_days_12_months']) ? ClauseValue::integer($terms['cap_days_12_months']) : null,
                'bands' => array_map(static function (mixed $band): array {
                    $band = ClauseValue::map($band);

                    return [
                        'fromYears' => ClauseValue::integer($band['from_years']),
                        'toYears' => null === $band['to_years'] ? null : ClauseValue::integer($band['to_years']),
                        'periods' => array_map(static function (mixed $period): array {
                            $period = ClauseValue::map($period);

                            return ['days' => ClauseValue::integer($period['days']), 'rate' => ClauseValue::rate($period['rate'])];
                        }, ClauseValue::list($band['periods'])),
                    ] + (isset($band['work_accident_extra_days']) ? ['workAccidentExtraDays' => ClauseValue::integer($band['work_accident_extra_days'])] : []);
                }, ClauseValue::list($terms['bands'])),
            ];
        }

        return new self(
            ClauseValue::integer($fields['seniority_months']),
            ClauseValue::text($fields['base']),
            ClauseValue::texts($fields['deduct']),
            self::CALENDAR_YEAR === $fields['rolling_months'] ? null : ClauseValue::integer($fields['rolling_months']),
            $byCategory,
            isset($fields['provident_takes_over_on_day']) ? ClauseValue::integer($fields['provident_takes_over_on_day']) : null,
            isset($fields['no_carence_when']) ? ClauseValue::texts($fields['no_carence_when']) : [],
            isset($fields['work_accident_seniority_months']) ? ClauseValue::integer($fields['work_accident_seniority_months']) : null,
        );
    }
}
