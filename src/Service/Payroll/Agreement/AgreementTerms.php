<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\Clause\AnnualBonusClause;
use App\Service\Payroll\Agreement\Clause\ApprenticePayClause;
use App\Service\Payroll\Agreement\Clause\DismissalIndemnityClause;
use App\Service\Payroll\Agreement\Clause\HealthClause;
use App\Service\Payroll\Agreement\Clause\HolidayBonusClause;
use App\Service\Payroll\Agreement\Clause\MealBenefitClause;
use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\NoticeClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\PaidBreakClause;
use App\Service\Payroll\Agreement\Clause\ProvidentClause;
use App\Service\Payroll\Agreement\Clause\PublicHolidaysClause;
use App\Service\Payroll\Agreement\Clause\RetirementIndemnityClause;
use App\Service\Payroll\Agreement\Clause\SeniorityBonusClause;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\Clause\TrialPeriodClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeForfaitsClause;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * A collective agreement's clauses in force on one day (conception § 16.1), read typed from the
 * regulatory snapshot of that day - the pay day, never the server's: a grid that changes on 1 May
 * applies to May's payslip, April's keeps the old one. Pure.
 *
 * A clause is the agreement's key named after its type (« agreement.idcc_3222.notice »); a clause
 * not yet in force on that day is absent (null). A value that does not hold its type's form - an
 * administrator's correction gone wrong - throws MissingRegulatoryValue, like any value a
 * calculation cannot read.
 */
final readonly class AgreementTerms
{
    /** @param array<string, object> $clauses by AgreementClauseType value */
    private function __construct(public string $idcc, public \DateTimeImmutable $day, private array $clauses)
    {
    }

    public static function at(CollectiveAgreement $agreement, RegulatorySnapshot $snapshot): self
    {
        $clauses = [];
        foreach ($agreement->getClauses() as $key => $type) {
            if ($key !== CollectiveAgreement::keyPrefix($agreement->getIdcc()).$type->value || !$snapshot->has($key)) {
                continue;
            }
            $tree = $snapshot->value($key)->getTree();
            $problems = AgreementClauseForms::problems($type, $tree, $agreement->getCategoryCodes(), $agreement->getLevelCodes(), $agreement->getLevelCodesWithoutCoefficient());
            if ([] !== $problems) {
                throw new MissingRegulatoryValue(\sprintf('Clause « %s » in force on %s does not hold its form: %s', $key, $snapshot->day->format('Y-m-d'), implode(' ; ', $problems)));
            }
            $clauses[$type->value] = match ($type) {
                AgreementClauseType::MinimumWage => MinimumWageClause::read($tree, $agreement->getLevels()),
                AgreementClauseType::PaidBreak => PaidBreakClause::read($tree),
                AgreementClauseType::AnnualBonus => AnnualBonusClause::read($tree),
                AgreementClauseType::ApprenticePay => ApprenticePayClause::read($tree),
                AgreementClauseType::SeniorityBonus => SeniorityBonusClause::read($tree),
                AgreementClauseType::WorkingTimeForfaits => WorkingTimeForfaitsClause::read($tree),
                AgreementClauseType::HolidayBonus => HolidayBonusClause::read($tree),
                AgreementClauseType::OvertimeBands => OvertimeBandsClause::read($tree),
                AgreementClauseType::PublicHolidays => PublicHolidaysClause::read($tree),
                AgreementClauseType::MealBenefit => MealBenefitClause::read($tree),
                AgreementClauseType::SickPay => SickPayClause::read($tree),
                AgreementClauseType::Provident => ProvidentClause::read($tree),
                AgreementClauseType::Health => HealthClause::read($tree),
                AgreementClauseType::TrialPeriod => TrialPeriodClause::read($tree),
                AgreementClauseType::Notice => NoticeClause::read($tree),
                AgreementClauseType::DismissalIndemnity => DismissalIndemnityClause::read($tree),
                AgreementClauseType::RetirementIndemnity => RetirementIndemnityClause::read($tree),
            };
        }

        return new self($agreement->getIdcc(), $snapshot->day, $clauses);
    }

    /** The regulatory key of a clause of this agreement (« agreement.idcc_3222.seniority_bonus »). */
    public function key(AgreementClauseType $type): string
    {
        return CollectiveAgreement::keyPrefix($this->idcc).$type->value;
    }

    public function has(AgreementClauseType $type): bool
    {
        return isset($this->clauses[$type->value]);
    }

    /** The clause of a type in force that day, typed as its class, or null. */
    public function clauseOf(AgreementClauseType $type): ?object
    {
        return $this->clauses[$type->value] ?? null;
    }

    public function minimumWage(): ?MinimumWageClause
    {
        return $this->clause(AgreementClauseType::MinimumWage, MinimumWageClause::class);
    }

    public function paidBreak(): ?PaidBreakClause
    {
        return $this->clause(AgreementClauseType::PaidBreak, PaidBreakClause::class);
    }

    public function annualBonus(): ?AnnualBonusClause
    {
        return $this->clause(AgreementClauseType::AnnualBonus, AnnualBonusClause::class);
    }

    public function apprenticePay(): ?ApprenticePayClause
    {
        return $this->clause(AgreementClauseType::ApprenticePay, ApprenticePayClause::class);
    }

    public function seniorityBonus(): ?SeniorityBonusClause
    {
        return $this->clause(AgreementClauseType::SeniorityBonus, SeniorityBonusClause::class);
    }

    public function workingTimeForfaits(): ?WorkingTimeForfaitsClause
    {
        return $this->clause(AgreementClauseType::WorkingTimeForfaits, WorkingTimeForfaitsClause::class);
    }

    public function holidayBonus(): ?HolidayBonusClause
    {
        return $this->clause(AgreementClauseType::HolidayBonus, HolidayBonusClause::class);
    }

    public function overtimeBands(): ?OvertimeBandsClause
    {
        return $this->clause(AgreementClauseType::OvertimeBands, OvertimeBandsClause::class);
    }

    public function publicHolidays(): ?PublicHolidaysClause
    {
        return $this->clause(AgreementClauseType::PublicHolidays, PublicHolidaysClause::class);
    }

    public function mealBenefit(): ?MealBenefitClause
    {
        return $this->clause(AgreementClauseType::MealBenefit, MealBenefitClause::class);
    }

    /** The clause Peyra calculates; null also for one it only shows yet (AgreementPending says so on the payslip). */
    public function sickPay(): ?SickPayClause
    {
        $clause = $this->clause(AgreementClauseType::SickPay, SickPayClause::class);

        return true === $clause?->isCalculated() ? $clause : null;
    }

    public function provident(): ?ProvidentClause
    {
        return $this->clause(AgreementClauseType::Provident, ProvidentClause::class);
    }

    public function health(): ?HealthClause
    {
        return $this->clause(AgreementClauseType::Health, HealthClause::class);
    }

    public function trialPeriod(): ?TrialPeriodClause
    {
        return $this->clause(AgreementClauseType::TrialPeriod, TrialPeriodClause::class);
    }

    public function notice(): ?NoticeClause
    {
        return $this->clause(AgreementClauseType::Notice, NoticeClause::class);
    }

    public function dismissalIndemnity(): ?DismissalIndemnityClause
    {
        return $this->clause(AgreementClauseType::DismissalIndemnity, DismissalIndemnityClause::class);
    }

    public function retirementIndemnity(): ?RetirementIndemnityClause
    {
        return $this->clause(AgreementClauseType::RetirementIndemnity, RetirementIndemnityClause::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function clause(AgreementClauseType $type, string $class): ?object
    {
        $clause = $this->clauses[$type->value] ?? null;

        return $clause instanceof $class ? $clause : null;
    }
}
