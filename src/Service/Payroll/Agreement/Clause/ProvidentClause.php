<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `provident`, `branch_regime: false`: no branch scheme, the dossier's own contracts - a contract required without more
 * (3222), or the guarantees and shares it must give (787). Information: nothing here is calculated.
 *
 * @phpstan-type ProvidentTerms array{seniorityMonths: int, employeeShare: BigDecimal, executivesRate: BigDecimal, deathCapitalMonths: int, deathPerChildMonths: int, incapacityFromDay: int, incapacityRate: BigDecimal}
 */
final readonly class ProvidentClause
{
    /** @param ProvidentTerms|null $imposed what the contract must give; rates are fractions */
    public function __construct(
        public bool $branchRegime,
        public string $companyContract,
        public ?array $imposed = null,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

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
