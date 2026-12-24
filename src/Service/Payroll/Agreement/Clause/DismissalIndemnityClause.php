<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigRational;

/**
 * `dismissal_indemnity`: a seniority threshold in months, bands of months of salary per year of seniority (exact
 * fractions: 1/5, 1/3, 1/2), a cap in months (null: none), the reference salary; `rule` says how it meets the law's.
 * One for `all_categories` (3222, 787), or one per category (1486): `$byCategory` then holds each category's, and the
 * clause itself has no band. With `$byTotalSeniority` (1486) the band the whole seniority falls in gives
 * its rate to every year, the first ones included. `form: legal` (1979) is the law's indemnity and nothing else: `$legal`.
 *
 * @phpstan-type IndemnityBand array{fromYears: int, toYears: int|null, monthsPerYear: BigRational}
 */
final readonly class DismissalIndemnityClause
{
    public const string LEGAL = 'legal';

    /**
     * @param list<IndemnityBand> $bands
     * @param array<string, self> $byCategory by category code; empty: the same for all
     */
    public function __construct(
        public string $rule,
        public int $seniorityMonths,
        public array $bands,
        public ?BigRational $capMonths,
        public string $reference,
        public bool $byTotalSeniority = false,
        public array $byCategory = [],
        public bool $legal = false,
    ) {
    }

    /** The terms of that category; null when the clause sets them by category and this one is unknown (no level on the fiche). */
    public function of(?string $category): ?self
    {
        return [] === $this->byCategory ? $this : ($this->byCategory[$category ?? ''] ?? null);
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $rule = ClauseValue::text($fields['rule']);
        if (isset($fields['all_categories'])) {
            return self::terms($rule, $fields['all_categories']);
        }
        unset($fields['rule']);
        $byCategory = array_map(static fn (mixed $node): self => self::terms($rule, $node), $fields);
        $first = reset($byCategory);

        return new self($rule, false === $first ? 0 : $first->seniorityMonths, [], null, false === $first ? '' : $first->reference, byCategory: $byCategory);
    }

    private static function terms(string $rule, mixed $node): self
    {
        $terms = ClauseValue::map($node);
        if (isset($terms['form'])) {
            return new self($rule, 0, [], null, self::LEGAL, legal: true);
        }
        $byTotalSeniority = isset($terms['bands_by_total_seniority']);

        return new self(
            $rule,
            ClauseValue::integer($terms['seniority_months']),
            array_map(static function (mixed $band): array {
                $band = ClauseValue::map($band);

                return [
                    'fromYears' => ClauseValue::integer($band['from_years']),
                    'toYears' => null === $band['to_years'] ? null : ClauseValue::integer($band['to_years']),
                    'monthsPerYear' => ClauseValue::fraction($band['months_per_year']),
                ];
            }, ClauseValue::list($terms[$byTotalSeniority ? 'bands_by_total_seniority' : 'bands'])),
            null === $terms['cap_months'] ? null : ClauseValue::fraction($terms['cap_months']),
            ClauseValue::text($terms['reference']),
            $byTotalSeniority,
        );
    }
}
