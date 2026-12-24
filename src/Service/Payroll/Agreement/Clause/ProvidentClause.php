<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Payroll\Hiring\HiringChecklist;
use Brick\Math\BigDecimal;

/**
 * `provident`, `branch_regime: false`: no branch scheme, the dossier's own contracts - a contract required without more
 * (3222), or the guarantees and shares it must give (787). `branch_regime: true` (1486): the scheme's rate of each
 * tranche, all risks and both shares together, the least share the employer pays and the executives' minimum.
 * `all_staff` (1979): one rate on tranche 1 for everybody, cadres included, and the employer's share of it: the branch scheme of that
 * one tranche (step 9D.5). `non_executives` (2216, step 9E.4): one rate on both tranches for them alone, each side's written by the text,
 * from the month the employee reaches the seniority. A contribution of the plan reads the branch's rate of its tranche, each side its share (step 9C.3); the rest is information.
 *
 * @phpstan-type ProvidentTerms array{seniorityMonths: int, employeeShare: BigDecimal, executivesRate: BigDecimal, deathCapitalMonths: int, deathPerChildMonths: int, incapacityFromDay: int, incapacityRate: BigDecimal}
 * @phpstan-type AllStaffRate array{rate: BigDecimal, employerShare: BigDecimal, executivesRate: BigDecimal}
 * @phpstan-type BranchRates array{tranche1: BigDecimal, tranche2: ?BigDecimal, employerMinimum: BigDecimal, executivesRate: BigDecimal}
 * @phpstan-type NonExecutivesRate array{rate: BigDecimal, employerRate: BigDecimal, employeeRate: BigDecimal, executivesRate: BigDecimal, seniorityMonths: int}
 */
final readonly class ProvidentClause
{
    /**
     * @param ProvidentTerms|null $imposed what the contract must give; rates are fractions
     * @param BranchRates|null    $branch  the branch scheme's, fractions; the executives' on tranche 1, paid by the employer
     * @param AllStaffRate|null $allStaff the branch scheme's when it is the same for everybody, fractions
     * @param NonExecutivesRate|null $nonExecutives the branch scheme's when it leaves the executives out, fractions
     */
    public function __construct(
        public bool $branchRegime,
        public string $companyContract,
        public ?array $imposed = null,
        public ?array $branch = null,
        public ?array $allStaff = null,
        public ?array $nonExecutives = null,
    ) {
    }

    /** The path a contribution of the plan names its tranche by, and the tranche's name. */
    public const array TRANCHES = ['tranche_1' => 'tranche 1', 'tranche_2' => 'tranche 2'];

    /** The branch's rate of a tranche (« tranche_1 »), in percent, both shares together; null without a branch scheme. The non-executives' (2216) is the same on both. */
    public function percentOf(?string $tranche): ?BigDecimal
    {
        $rate = match ($tranche) {
            'tranche_1' => $this->branch['tranche1'] ?? $this->nonExecutives['rate'] ?? null,
            'tranche_2' => $this->branch['tranche2'] ?? $this->nonExecutives['rate'] ?? null,
            default => null,
        };

        return $rate?->multipliedBy(100)->strippedOfTrailingZeros();
    }

    /** What one side pays of it, in percent, when the text writes it (2216); null: the plan de paie splits the rate. */
    public function writtenPercent(bool $employer): ?BigDecimal
    {
        return ($this->nonExecutives[$employer ? 'employerRate' : 'employeeRate'] ?? null)?->multipliedBy(100)->strippedOfTrailingZeros();
    }

    /**
     * Whether the branch's contributions are due for this employee: always but under a scheme of the non-executives, which leaves the
     * executives out and starts in the month the employee reaches the seniority (2216, art. 13.1), if the contract lasts until then.
     */
    public function isDueFor(bool $executive, ?\DateTimeImmutable $hiredOn, \DateTimeImmutable $payDay, ?\DateTimeImmutable $leavesOn): bool
    {
        if (null === $this->nonExecutives) {
            return true;
        }
        $last = null !== $leavesOn && $leavesOn < $payDay ? $leavesOn : $payDay;

        return !$executive && (null === $hiredOn || HiringChecklist::addMonths($hiredOn, $this->nonExecutives['seniorityMonths']) <= $last);
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        if (isset($fields['all_staff'])) {
            $staff = ClauseValue::map($fields['all_staff']);
            $all = [
                'rate' => ClauseValue::rate($staff['rate']),
                'employerShare' => ClauseValue::rate($staff['employer_percent']),
                'executivesRate' => ClauseValue::rate(ClauseValue::map($fields['executives_minimum'])['employer_rate']),
            ];

            return new self(ClauseValue::boolean($fields['branch_regime']), 'required', branch: [
                'tranche1' => $all['rate'],
                'tranche2' => null,
                'employerMinimum' => $all['employerShare'],
                'executivesRate' => $all['executivesRate'],
            ], allStaff: $all);
        }
        if (isset($fields['non_executives'])) {
            $terms = ClauseValue::map($fields['non_executives']);

            return new self(ClauseValue::boolean($fields['branch_regime']), 'required', nonExecutives: [
                'rate' => ClauseValue::rate($terms['rate']),
                'employerRate' => ClauseValue::rate($terms['employer_rate']),
                'employeeRate' => ClauseValue::rate($terms['employee_rate']),
                'executivesRate' => ClauseValue::rate(ClauseValue::map($fields['executives_minimum'])['employer_rate']),
                'seniorityMonths' => ClauseValue::integer($fields['seniority_months']),
            ]);
        }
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
