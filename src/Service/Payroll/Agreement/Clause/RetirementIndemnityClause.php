<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigRational;

/**
 * `retirement_indemnity`: a voluntary departure in months of salary, exact fractions - by thresholds of years, the
 * last one reached (3222), or a base and so much for each complete year from the `departurePerYearFrom`-th
 * (`base_plus_per_year`: 787 on the last monthly salary, 1486 on the reference it names) -, a mandatory retirement by the form named; `rule` says how it
 * meets the law's. `categories` (1979: the cadres) are the only ones it is for; the law's indemnity holds for the others.
 * `bands_by_category` (2216, step 9E.1): per category, bands of months per year of seniority, a seniority and a cap; read and shown,
 * not calculated yet (`isCalculated()`, step 9E.6).
 *
 * @phpstan-type DepartureTerms array{seniorityYearsMin: int, bands: list<array{fromYears: int, toYears: int|null, monthsPerYear: BigRational}>, capMonths: BigRational}
 */
final readonly class RetirementIndemnityClause
{
    public const string BASE_PLUS_PER_YEAR = 'base_plus_per_year';
    public const string BANDS_BY_CATEGORY = 'bands_by_category';

    /**
     * @param list<array{years: int, months: BigRational}> $departureThresholds increasing; empty for `base_plus_per_year`
     * @param array<string, DepartureTerms> $departureByCategory by category code; empty but for `bands_by_category`
     * @param list<string>|null $categories the codes it is for; null: every category
     */
    public function __construct(
        public string $rule,
        public string $departureForm,
        public int $departureSeniorityYearsMin,
        public array $departureThresholds,
        public string $mandatoryForm,
        public ?BigRational $departureBaseMonths = null,
        public ?BigRational $departurePerYearMonths = null,
        public ?int $departurePerYearFrom = null,
        public ?string $departureReference = null,
        public ?array $categories = null,
        public array $departureByCategory = [],
    ) {
    }

    /** False for the voluntary departure PayslipSeverance does not know yet: the law's indemnity is then proposed, and the payslip says so. */
    public function isCalculated(): bool
    {
        return [] === $this->departureByCategory;
    }

    /** Whether it is for that category; an unknown one (no level on the fiche) has no right of its own. */
    public function appliesTo(?string $category): bool
    {
        return null === $this->categories || \in_array($category, $this->categories, true);
    }

    /**
     * 787, art. 6.2.4.1: the departure stands on « le dernier montant brut du salaire mensuel y compris la prime
     * d'ancienneté », not on the reference salary of the law (the better of twelve and three months), entered.
     */
    public function isOnLastSalary(): bool
    {
        return self::BASE_PLUS_PER_YEAR === $this->departureForm && null === $this->departureReference;
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $departure = ClauseValue::map($fields['departure']);
        if (self::BANDS_BY_CATEGORY === $departure['form']) {
            $byCategory = array_map(static function (mixed $node): array {
                $terms = ClauseValue::map($node);

                return [
                    'seniorityYearsMin' => ClauseValue::integer($terms['seniority_years_min']),
                    'bands' => array_map(static function (mixed $band): array {
                        $band = ClauseValue::map($band);

                        return [
                            'fromYears' => ClauseValue::integer($band['from_years']),
                            'toYears' => null === $band['to_years'] ? null : ClauseValue::integer($band['to_years']),
                            'monthsPerYear' => ClauseValue::fraction($band['months_per_year']),
                        ];
                    }, ClauseValue::list($terms['bands'])),
                    'capMonths' => ClauseValue::fraction($terms['cap_months']),
                ];
            }, array_diff_key($departure, ['form' => true, 'reference' => true]));

            return new self(
                ClauseValue::text($fields['rule']),
                self::BANDS_BY_CATEGORY,
                [] === $byCategory ? 0 : min(array_column($byCategory, 'seniorityYearsMin')),
                [],
                ClauseValue::text(ClauseValue::map($fields['mandatory'])['form']),
                departureReference: ClauseValue::text($departure['reference']),
                departureByCategory: $byCategory,
            );
        }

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
            isset($departure['reference']) ? ClauseValue::text($departure['reference']) : null,
            isset($fields['categories']) ? ClauseValue::texts($fields['categories']) : null,
        );
    }
}
