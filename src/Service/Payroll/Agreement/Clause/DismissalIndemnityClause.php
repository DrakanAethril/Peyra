<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * `dismissal_indemnity`: a seniority threshold in months, bands of months of salary per year of seniority (exact
 * fractions: 1/5, 1/3, 1/2), a cap in months (null: none), the reference salary; `rule` says how it meets the law's.
 * One for `all_categories` (3222, 787), or one per category (1486): `$byCategory` then holds each category's, and the
 * clause itself has no band. With `$byTotalSeniority` (1486) the band the whole seniority falls in gives
 * its rate to every year, the first ones included. `form: legal` (1979) is the law's indemnity and nothing else: `$legal`.
 *
 * 2216 (step 9E.1) adds a rate of its own below five years, another beyond forty years of presence, out of the cap, and a raise of an
 * economic dismissal from an age on (AgreementSeverance, step 9E.6). An executive dismissed soon after losing that status keeps what he
 * had earned (`former_status_years`): never calculated, the last payslip asks to check it.
 *
 * @phpstan-type IndemnityBand array{fromYears: int, toYears: int|null, monthsPerYear: BigRational}
 * @phpstan-type EconomicExtra array{fromAge: int, rate: BigDecimal}
 */
final readonly class DismissalIndemnityClause
{
    public const string LEGAL = 'legal';

    /**
     * @param list<IndemnityBand> $bands
     * @param array<string, self> $byCategory by category code; empty: the same for all
     * @param EconomicExtra|null $economicExtra a fraction of the indemnity, more, from that age on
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
        /** The rate of a seniority below five years, in place of the bands'. */
        public ?BigRational $below5Years = null,
        /** The rate of the years of presence beyond the fortieth, out of the cap. */
        public ?BigRational $beyond40Years = null,
        public ?array $economicExtra = null,
        /** The years after the loss of this category during which what it had earned is kept. */
        public ?int $formerStatusYears = null,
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
            return new self($rule, 0, [], null, self::LEGAL, legal: true, economicExtra: self::economicExtra($terms));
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
            below5Years: isset($terms['below_5_years']) ? ClauseValue::fraction(ClauseValue::map($terms['below_5_years'])['months_per_year']) : null,
            beyond40Years: isset($terms['beyond_40_years']) ? ClauseValue::fraction(ClauseValue::map($terms['beyond_40_years'])['months_per_year']) : null,
            economicExtra: self::economicExtra($terms),
            formerStatusYears: isset($terms['former_status_years']) ? ClauseValue::integer($terms['former_status_years']) : null,
        );
    }

    /**
     * @param array<array-key, mixed> $terms
     *
     * @return EconomicExtra|null
     */
    private static function economicExtra(array $terms): ?array
    {
        if (!isset($terms['economic_dismissal_extra'])) {
            return null;
        }
        $extra = ClauseValue::map($terms['economic_dismissal_extra']);

        return ['fromAge' => ClauseValue::integer($extra['from_age']), 'rate' => ClauseValue::rate($extra['percent'])];
    }
}
