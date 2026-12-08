<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigRational;

/**
 * `retirement_indemnity` (3222): a voluntary departure by thresholds of years (the last one reached,
 * in months of salary, exact fractions), a mandatory retirement by the form named; `rule` says how it
 * meets the law's.
 */
final readonly class RetirementIndemnityClause
{
    /** @param list<array{years: int, months: BigRational}> $departureThresholds increasing */
    public function __construct(
        public string $rule,
        public string $departureForm,
        public int $departureSeniorityYearsMin,
        public array $departureThresholds,
        public string $mandatoryForm,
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
            }, ClauseValue::list($departure['thresholds'])),
            ClauseValue::text(ClauseValue::map($fields['mandatory'])['form']),
        );
    }
}
