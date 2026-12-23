<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `provident`, `branch_regime: false`: no branch scheme, the dossier's own contracts - a contract required without more
 * (3222), or the guarantees and shares it must give (787). `branch_regime: true` (1486): the scheme's rate of each
 * tranche, all risks and both shares together, the least share the employer pays and the executives' minimum.
 * Information: nothing here is calculated.
 *
 * @phpstan-type ProvidentTerms array{seniorityMonths: int, employeeShare: BigDecimal, executivesRate: BigDecimal, deathCapitalMonths: int, deathPerChildMonths: int, incapacityFromDay: int, incapacityRate: BigDecimal}
 * @phpstan-type BranchRates array{tranche1: BigDecimal, tranche2: BigDecimal, employerMinimum: BigDecimal, executivesRate: BigDecimal}
 */
final readonly class ProvidentClause
{
    /**
     * @param ProvidentTerms|null $imposed what the contract must give; rates are fractions
     * @param BranchRates|null    $branch  the branch scheme's, fractions; the executives' on tranche 1, paid by the employer
     */
    public function __construct(
        public bool $branchRegime,
        public string $companyContract,
        public ?array $imposed = null,
        public ?array $branch = null,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        if (isset($fields['rates'])) {
            $rates = ClauseValue::map($fields['rates']);

            return new self(ClauseValue::boolean($fields['branch_regime']), 'required', branch: [
                'tranche1' => ClauseValue::rate($rates['tranche_1']),
                'tranche2' => ClauseValue::rate($rates['tranche_2']),
                'employerMinimum' => ClauseValue::rate($fields['employer_percent_min']),
                'executivesRate' => ClauseValue::rate(ClauseValue::map($fields['executives_minimum'])['employer_rate']),
            ]);
        }

        if (!isset($fields['guarantees'])) {
            return new self(ClauseValue::boolean($fields['branch_regime']), ClauseValue::text($fields['company_contract']));
        }
        $guarantees = ClauseValue::map($fields['guarantees']);

        return new self(ClauseValue::boolean($fields['branch_regime']), 'required', [
            'seniorityMonths' => ClauseValue::integer($fields['seniority_months']),
            'employeeShare' => ClauseValue::rate($fields['employee_share']),
            'executivesRate' => ClauseValue::rate(ClauseValue::map($fields['executives_extra'])['employer_rate']),
            'deathCapitalMonths' => ClauseValue::integer($guarantees['death_capital_months']),
            'deathPerChildMonths' => ClauseValue::integer($guarantees['death_per_child_months']),
            'incapacityFromDay' => ClauseValue::integer($guarantees['incapacity_from_day']),
            'incapacityRate' => ClauseValue::rate($guarantees['incapacity_rate_gross']),
        ]);
    }
}
