<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigRational;

/**
 * `dismissal_indemnity`, `all_categories` (3222, 787): a seniority threshold in months, bands of months of
 * salary per year of seniority (exact fractions: 1/5, 1/3, 1/2), a cap in months (null: none), the reference
 * salary; `rule` says how it meets the law's.
 *
 * @phpstan-type IndemnityBand array{fromYears: int, toYears: int|null, monthsPerYear: BigRational}
 */
final readonly class DismissalIndemnityClause
{
    /** @param list<IndemnityBand> $bands */
    public function __construct(
        public string $rule,
        public int $seniorityMonths,
        public array $bands,
        public ?BigRational $capMonths,
        public string $reference,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $terms = ClauseValue::map($fields['all_categories']);

        return new self(
            ClauseValue::text($fields['rule']),
            ClauseValue::integer($terms['seniority_months']),
            array_map(static function (mixed $band): array {
                $band = ClauseValue::map($band);

                return [
                    'fromYears' => ClauseValue::integer($band['from_years']),
                    'toYears' => null === $band['to_years'] ? null : ClauseValue::integer($band['to_years']),
                    'monthsPerYear' => ClauseValue::fraction($band['months_per_year']),
                ];
            }, ClauseValue::list($terms['bands'])),
            null === $terms['cap_months'] ? null : ClauseValue::fraction($terms['cap_months']),
            ClauseValue::text($terms['reference']),
        );
    }
}
