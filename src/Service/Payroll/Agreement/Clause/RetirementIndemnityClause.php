<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigRational;

/**
 * `retirement_indemnity`: a voluntary departure in months of salary, exact fractions - by thresholds of years, the
 * last one reached (3222), or a base and so much for each complete year from the `departurePerYearFrom`-th
 * (`base_plus_per_year`, 787; its effect on the payslip comes at step 9B.3) -, a mandatory retirement by the form named; `rule` says how it
 * meets the law's.
 */
final readonly class RetirementIndemnityClause
{
    /** @param list<array{years: int, months: BigRational}> $departureThresholds increasing; empty for `base_plus_per_year` */
    public function __construct(
        public string $rule,
        public string $departureForm,
        public int $departureSeniorityYearsMin,
        public array $departureThresholds,
        public string $mandatoryForm,
        public ?BigRational $departureBaseMonths = null,
        public ?BigRational $departurePerYearMonths = null,
        public ?int $departurePerYearFrom = null,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $departure = ClauseValue::map($fields['departure']);

        return new self(
            ClauseValue::text($fields['rule']),
            ClauseValue::text($departure['form']),
            ClauseValue::integer($departure['seniority_years_min']),
            array_map(static function (mixed $threshold): array {
                $threshold = ClauseValue::map($threshold);

                return ['years' => ClauseValue::integer($threshold['years']), 'months' => ClauseValue::fraction($threshold['months'])];
            }, ClauseValue::list($departure['thresholds'] ?? [])),
            ClauseValue::text(ClauseValue::map($fields['mandatory'])['form']),
            isset($departure['base_months']) ? ClauseValue::fraction($departure['base_months']) : null,
            isset($departure['per_year_months']) ? ClauseValue::fraction($departure['per_year_months']) : null,
            isset($departure['per_year_from']) ? ClauseValue::integer($departure['per_year_from']) : null,
        );
    }
}
