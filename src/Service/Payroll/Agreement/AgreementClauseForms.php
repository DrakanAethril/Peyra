<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\Clause\AnnualBonusClause;
use App\Service\Payroll\Agreement\Clause\ApprenticePayClause;
use App\Service\Payroll\Agreement\Clause\DismissalIndemnityClause;
use App\Service\Payroll\Agreement\Clause\HolidayBonusClause;
use App\Service\Payroll\Agreement\Clause\MealBenefitClause;
use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\PaidBreakClause;
use App\Service\Payroll\Agreement\Clause\RetirementIndemnityClause;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Regulatory\RegulatoryTree;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Checks the value of a convention's clause against the forms its type knows (conception § 16.1).
 * Pure. A form enters the code with the first convention that uses it (lot 9, « Où entre chaque
 * type »); one not built yet is refused with « forme pas encore construite » and the field that
 * carries it, so that a file never reaches a payslip with a shape nothing reads.
 *
 * The value is RegulatoryTree's: numbers are exact decimal texts. Every fault names its field,
 * as a path from the value (« value.amounts.N9 »).
 *
 * @phpstan-import-type Node from RegulatoryTree
 */
final class AgreementClauseForms
{
    /** @var list<string> */
    private array $problems = [];

    /**
     * @param list<string> $categories the convention's category codes
     * @param list<string> $levels     the codes of its grid
     * @param list<string> $withoutCoefficient the levels of the grid that have none (787's indice 40)
     */
    private function __construct(private readonly array $categories, private readonly array $levels, private readonly array $withoutCoefficient)
    {
    }

    /**
     * @param Node         $value
     * @param list<string> $categories
     * @param list<string> $levels
     * @param list<string> $withoutCoefficient
     *
     * @return list<string>
     */
    public static function problems(AgreementClauseType $type, string|bool|array|null $value, array $categories, array $levels, array $withoutCoefficient = []): array
    {
        $forms = new self($categories, $levels, $withoutCoefficient);
        match ($type) {
            AgreementClauseType::MinimumWage => $forms->minimumWage($value),
            AgreementClauseType::ApprenticePay => $forms->apprenticePay($value),
            AgreementClauseType::SeniorityBonus => $forms->seniorityBonus($value),
            AgreementClauseType::WorkingTimeForfaits => $forms->workingTimeForfaits($value),
            AgreementClauseType::HolidayBonus => $forms->holidayBonus($value),
            AgreementClauseType::OvertimeBands => $forms->overtimeBands($value),
            AgreementClauseType::PublicHolidays => $forms->publicHolidays($value),
            AgreementClauseType::MealBenefit => $forms->mealBenefit($value),
            AgreementClauseType::PaidBreak => $forms->paidBreak($value),
            AgreementClauseType::AnnualBonus => $forms->annualBonus($value),
            AgreementClauseType::SickPay => $forms->sickPay($value),
            AgreementClauseType::Provident => $forms->provident($value),
            AgreementClauseType::Health => $forms->health($value),
            AgreementClauseType::TrialPeriod => $forms->trialPeriod($value),
            AgreementClauseType::Notice => $forms->notice($value),
            AgreementClauseType::DismissalIndemnity => $forms->dismissalIndemnity($value),
            AgreementClauseType::RetirementIndemnity => $forms->retirementIndemnity($value),
        };

        return $forms->problems;
    }

    /**
     * `monthly_amount` (3222): a monthly minimum for every level of the grid, compared with the base salary;
     * `annual_points` (787): a year's minimum from the level's coefficient; `hourly_rate` (1979): an hour's, for every level,
     * and with a paid break (2216) the monthly amount that counts it, the year's, and the forfaits' in days.
     */
    private function minimumWage(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['monthly_amount', MinimumWageClause::ANNUAL_POINTS, MinimumWageClause::HOURLY_RATE])) {
            return;
        }
        if (\is_array($value) && 'annual_points' === ($value['form'] ?? null)) {
            $this->annualPoints($value);

            return;
        }
        if (\is_array($value) && MinimumWageClause::HOURLY_RATE === ($value['form'] ?? null)) {
            if (\array_key_exists('paid_break_hours', $value)) {
                $this->hourlyWithBreak($value);

                return;
            }
            $fields = $this->map($value, 'value', ['form', 'compared_with', 'rates']);
            if (null !== $fields) {
                $this->distinctChoices($fields['compared_with'], 'value.compared_with', ['base_salary', MinimumWageClause::STRUCTURAL_OVERTIME]);
                $this->amountsByLevel($fields['rates'], 'value.rates');
            }

            return;
        }
        $fields = $this->map($value, 'value', ['form', 'reference_hours', 'compared_with', 'amounts']);
        if (null === $fields) {
            return;
        }
        $this->number($fields['reference_hours'], 'value.reference_hours', positive: true);
        foreach ($this->list($fields['compared_with'], 'value.compared_with') ?? [] as $index => $element) {
            $this->form($element, 'value.compared_with.'.$index, ['base_salary']);
        }
        $this->amountsByLevel($fields['amounts'], 'value.amounts');
    }

    /**
     * 2216: the grid's rates for the reference hours and their paid break; the monthly and annual amounts it publishes for them, and the
     * annual minimum of a forfait in days by months spent in the level. `levels_without_minimum`: off the grid, said rather than forgotten.
     */
    private function hourlyWithBreak(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['form', 'compared_with', 'reference_hours', 'paid_break_hours', 'rates'], ['levels_without_minimum', 'monthly_guaranteed', 'annual_guaranteed', 'forfait_days_annual_minimum']);
        if (null === $fields) {
            return;
        }
        $this->distinctChoices($fields['compared_with'], 'value.compared_with', ['base_salary', MinimumWageClause::PAID_BREAK]);
        $this->number($fields['reference_hours'], 'value.reference_hours', positive: true);
        $this->number($fields['paid_break_hours'], 'value.paid_break_hours', positive: true);
        $without = [];
        if (\array_key_exists('levels_without_minimum', $fields)) {
            $this->distinctChoices($fields['levels_without_minimum'], 'value.levels_without_minimum', $this->levels);
            $without = array_values(array_filter($this->list($fields['levels_without_minimum'], 'value.levels_without_minimum') ?? [], \is_string(...)));
        }
        $this->amountsByLevel($fields['rates'], 'value.rates', $without, 3);
        foreach (['monthly_guaranteed', 'annual_guaranteed'] as $field) {
            if (\array_key_exists($field, $fields)) {
                $this->amountsByLevel($fields[$field], 'value.'.$field, $without);
            }
        }
        $forfait = \array_key_exists('forfait_days_annual_minimum', $fields) ? $this->map($fields['forfait_days_annual_minimum'], 'value.forfait_days_annual_minimum', ['days', 'amounts']) : null;
        if (null === $forfait) {
            return;
        }
        $this->integer($forfait['days'], 'value.forfait_days_annual_minimum.days', positive: true);
        foreach ($this->map($forfait['amounts'], 'value.forfait_days_annual_minimum.amounts') ?? [] as $code => $steps) {
            $path = 'value.forfait_days_annual_minimum.amounts.'.$code;
            if (!$this->level((string) $code, $path)) {
                continue;
            }
            $previous = null;
            foreach ($this->list($steps, $path) ?? [] as $index => $step) {
                $step = $this->map($step, $path.'.'.$index, ['from_months', 'amount']);
                if (null === $step) {
                    continue;
                }
                $from = $this->integer($step['from_months'], $path.'.'.$index.'.from_months');
                if (null !== $from && (null === $previous ? 0 !== $from : $from <= $previous)) {
                    $this->problems[] = $path.'.'.$index.'.from_months : les mois dans le niveau partent de 0 et sont croissants.';
                }
                $previous = $from ?? $previous;
                $this->money($step['amount'], $path.'.'.$index.'.amount', positive: true);
            }
        }
    }

    /**
     * One amount in euros for every level of the grid, none forgotten.
     *
     * @param list<string> $without the levels the text leaves out
     */
    private function amountsByLevel(mixed $node, string $path, array $without = [], int $scale = 2): void
    {
        $amounts = $this->map($node, $path);
        if (null === $amounts) {
            return;
        }
        foreach ($amounts as $code => $amount) {
            if (\in_array((string) $code, $without, true)) {
                $this->problems[] = $path.'.'.$code.' : ce niveau est dit sans minimum.';
            } elseif ($this->level((string) $code, $path.'.'.$code)) {
                $this->money($amount, $path.'.'.$code, positive: true, scale: $scale);
            }
        }
        foreach (array_diff($this->levels, $without, array_map(strval(...), array_keys($amounts))) as $missing) {
            $this->problems[] = \sprintf('%s : le niveau « %s » de la grille n’a pas de minimum.', $path, $missing);
        }
    }

    /**
     * The first points of the coefficient at the base value, the others at the hierarchical one, over twelve months; a
     * level without coefficient has its own annual minimum. Checked on each payslip at a twelfth.
     */
    private function annualPoints(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['form', 'base_points', 'base_value', 'hierarchical_value', 'reference_hours', 'compared_with', 'monthly_check'], ['member_annual_minimum']);
        if (null === $fields) {
            return;
        }
        $this->integer($fields['base_points'], 'value.base_points', positive: true);
        $this->money($fields['base_value'], 'value.base_value', positive: true);
        $this->money($fields['hierarchical_value'], 'value.hierarchical_value', positive: true);
        $this->number($fields['reference_hours'], 'value.reference_hours', positive: true);
        foreach ($this->list($fields['compared_with'], 'value.compared_with') ?? [] as $index => $element) {
            $this->form($element, 'value.compared_with.'.$index, ['base_salary']);
        }
        $this->form($fields['monthly_check'], 'value.monthly_check', ['annual_divided_by_12']);
        $members = \array_key_exists('member_annual_minimum', $fields) ? $this->map($fields['member_annual_minimum'], 'value.member_annual_minimum') ?? [] : [];
        foreach ($members as $code => $amount) {
            $path = 'value.member_annual_minimum.'.$code;
            if ($this->level((string) $code, $path)) {
                if (!\in_array((string) $code, $this->withoutCoefficient, true)) {
                    $this->problems[] = $path.' : ce niveau a un coefficient, ses points font son minimum.';
                }
                $this->money($amount, $path, positive: true);
            }
        }
        foreach (array_diff($this->withoutCoefficient, array_map(strval(...), array_keys($members))) as $missing) {
            $this->problems[] = \sprintf('value.member_annual_minimum : le niveau « %s », sans coefficient, n’a pas de minimum.', $missing);
        }
    }

    /**
     * `grid_by_level`, mode `minimum` (3222): an amount per level and per threshold of years; a company's bonus may stand
     * for it. `point_multiple`, mode `entitlement` (787): so many times the point a year, paid by twelfths.
     */
    private function seniorityBonus(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['grid_by_level', 'point_multiple'])) {
            return;
        }
        if (\is_array($value) && 'point_multiple' === ($value['form'] ?? null)) {
            $this->pointMultiple($value);

            return;
        }
        $fields = $this->map($value, 'value', ['form', 'thresholds_years', 'reference_hours', 'part_time', 'mode', 'amounts']);
        if (null === $fields) {
            return;
        }
        $this->form($fields['mode'], 'value.mode', ['minimum']);
        $this->form($fields['part_time'], 'value.part_time', ['prorata_hours']);
        $this->number($fields['reference_hours'], 'value.reference_hours', positive: true);
        $thresholds = $this->increasingIntegers($fields['thresholds_years'], 'value.thresholds_years');
        $amounts = $this->map($fields['amounts'], 'value.amounts');
        if (null === $amounts) {
            return;
        }
        foreach ($amounts as $code => $row) {
            $path = 'value.amounts.'.$code;
            if (!$this->level((string) $code, $path)) {
                continue;
            }
            $items = $this->list($row, $path);
            if (null === $items) {
                continue;
            }
            if (null !== $thresholds && \count($items) !== \count($thresholds)) {
                $this->problems[] = \sprintf('%s : un montant par seuil d’ancienneté (%d attendus).', $path, \count($thresholds));
                continue;
            }
            $previous = null;
            foreach ($items as $index => $amount) {
                $read = $this->money($amount, $path.'.'.$index, positive: true);
                if (null !== $read && null !== $previous && $read->isLessThan($previous)) {
                    $this->problems[] = \sprintf('%s.%d : un montant ne baisse pas d’un seuil au suivant.', $path, $index);
                }
                $previous = $read ?? $previous;
            }
        }
    }

    private function pointMultiple(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['form', 'point', 'thresholds_years', 'multiples', 'reference_hours', 'period', 'part_time', 'categories', 'mode', 'kept_during']);
        if (null === $fields) {
            return;
        }
        $this->form($fields['point'], 'value.point', ['base_value']);
        $this->form($fields['period'], 'value.period', ['annual_paid_monthly']);
        $this->form($fields['part_time'], 'value.part_time', ['prorata_hours']);
        $this->form($fields['categories'], 'value.categories', ['all']);
        $this->form($fields['mode'], 'value.mode', ['entitlement']);
        $this->number($fields['reference_hours'], 'value.reference_hours', positive: true);
        $this->distinctChoices($fields['kept_during'], 'value.kept_during', ['maintained_absence', 'unpaid_absence_up_to_6_working_days']);
        $thresholds = $this->increasingIntegers($fields['thresholds_years'], 'value.thresholds_years');
        $multiples = $this->increasingIntegers($fields['multiples'], 'value.multiples');
        if (null !== $thresholds && null !== $multiples && \count($thresholds) !== \count($multiples)) {
            $this->problems[] = \sprintf('value.multiples : un multiple par seuil d’ancienneté (%d attendus).', \count($thresholds));
        }
    }

    /**
     * `working_time_forfaits` (1486): each modality of the working time under its name - its code, its label, its weekly hours
     * or its days a year (one of them at least), what it raises the minimum to, and who may have it.
     */
    private function workingTimeForfaits(mixed $value): void
    {
        $codes = [];
        foreach ($this->map($value, 'value') ?? [] as $name => $node) {
            $path = 'value.'.$name;
            $fields = $this->map($node, $path, ['code', 'label', 'eligibility'], ['weekly_hours', 'included_variation_percent', 'max_days', 'minimum_percent', 'minimum_percent_by_level']);
            if (null === $fields) {
                continue;
            }
            if (!\is_string($fields['code']) || 1 !== preg_match('/^[a-z][a-z0-9_]{0,15}$/', $fields['code'])) {
                $this->problems[] = $path.'.code : un code en snake_case, 16 caractères au plus.';
            } elseif (\in_array($fields['code'], $codes, true)) {
                $this->problems[] = $path.'.code : code déjà employé.';
            } else {
                $codes[] = $fields['code'];
            }
            if (!\is_string($fields['label']) || '' === trim($fields['label']) || RegulatoryTree::isNumber($fields['label'])) {
                $this->problems[] = $path.'.label : un libellé.';
            }
            if (!\array_key_exists('weekly_hours', $fields) && !\array_key_exists('max_days', $fields)) {
                $this->problems[] = $path.' : des heures par semaine (weekly_hours) ou des jours par an (max_days).';
            }
            if (\array_key_exists('weekly_hours', $fields)) {
                $this->number($fields['weekly_hours'], $path.'.weekly_hours', positive: true);
            }
            if (\array_key_exists('included_variation_percent', $fields)) {
                $this->percent($fields['included_variation_percent'], $path.'.included_variation_percent');
            }
            if (\array_key_exists('max_days', $fields)) {
                $this->integer($fields['max_days'], $path.'.max_days', positive: true);
            }
            if (\array_key_exists('minimum_percent', $fields)) {
                $this->raisedPercent($fields['minimum_percent'], $path.'.minimum_percent');
            }
            foreach (\array_key_exists('minimum_percent_by_level', $fields) ? $this->map($fields['minimum_percent_by_level'], $path.'.minimum_percent_by_level') ?? [] : [] as $code => $percent) {
                $levelPath = $path.'.minimum_percent_by_level.'.$code;
                if ($this->level((string) $code, $levelPath)) {
                    $this->raisedPercent($percent, $levelPath);
                }
            }
            $this->eligibility($fields['eligibility'], $path.'.eligibility');
        }
    }

    private function eligibility(mixed $node, string $path): void
    {
        $fields = $this->map($node, $path, ['categories'], ['min_salary', 'min_level', 'or_salary_above']);
        if (null === $fields) {
            return;
        }
        $this->distinctChoices($fields['categories'], $path.'.categories', $this->categories);
        if (\array_key_exists('min_salary', $fields)) {
            $this->form($fields['min_salary'], $path.'.min_salary', [WorkingTimeModality::MONTHLY_CEILING]);
        }
        if (\array_key_exists('min_level', $fields)) {
            \is_string($fields['min_level']) ? $this->level($fields['min_level'], $path.'.min_level') : $this->problems[] = $path.'.min_level : un mot attendu.';
        }
        if (\array_key_exists('or_salary_above', $fields)) {
            $this->form($fields['or_salary_above'], $path.'.or_salary_above', [WorkingTimeModality::TWICE_ANNUAL_CEILING]);
            if (!\array_key_exists('min_level', $fields)) {
                $this->problems[] = $path.'.or_salary_above : ce salaire remplace un niveau (min_level), qui manque.';
            }
        }
    }

    /** `percent_of_leave_pay`: a rate of the paid leave pay of the payslip, `leave_taken` (3222) or `all_leave_pay` (1486). */
    private function holidayBonus(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['percent_of_leave_pay'])) {
            return;
        }
        $fields = $this->map($value, 'value', ['form', 'rate', 'paid_with']);
        if (null === $fields) {
            return;
        }
        $this->percent($fields['rate'], 'value.rate');
        $this->form($fields['paid_with'], 'value.paid_with', [HolidayBonusClause::LEAVE_TAKEN, HolidayBonusClause::ALL_LEAVE_PAY]);
    }

    /**
     * `bands: legal`: the Code du travail's premiums, with a floor when the convention sets one; nothing changes on the
     * payslip. Or the convention's own bands (787): one after the other from the 36th hour, the last one possibly open. With a
     * collective time above the legal one (1979: 39 hours), the hours of the month it makes and those of them that are overtime
     * every week, « structurelles »; then the yearly quota and the rest that may replace each band, in percent of the hours.
     */
    private function overtimeBands(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['collective_weekly_hours', 'bands'], ['minimum_rate', 'payment', 'monthly_hours', 'structural_overtime_hours', 'annual_quota_hours', 'replacement_rest']);
        if (null === $fields) {
            return;
        }
        if (!\is_string($fields['bands'])) {
            $next = OvertimeBandsClause::FIRST_HOUR;
            foreach ($this->list($fields['bands'], 'value.bands') ?? [] as $i => $node) {
                $path = 'value.bands['.$i.']';
                $band = $this->map($node, $path, ['from_hour', 'to_hour', 'rate']);
                if (null === $band) {
                    return;
                }
                $from = $this->integer($band['from_hour'], $path.'.from_hour', positive: true);
                $to = null === $band['to_hour'] ? null : $this->integer($band['to_hour'], $path.'.to_hour', positive: true);
                $this->percent($band['rate'], $path.'.rate');
                if (null !== $from && $from !== $next) {
                    $this->problems[] = 0 === $next ? $path.'.from_hour : la tranche précédente est sans fin.' : \sprintf('%s.from_hour : %d attendue, les tranches se suivent depuis la 36e heure.', $path, $next);
                }
                if (null !== $from && null !== $to && $to < $from) {
                    $this->problems[] = $path.'.to_hour : la dernière heure suit la première.';
                }
                $next = null === $to ? 0 : $to + 1;
            }
        } else {
            $this->form($fields['bands'], 'value.bands', [OvertimeBandsClause::LEGAL]);
        }
        if (\array_key_exists('payment', $fields)) {
            $this->form($fields['payment'], 'value.payment', ['written_agreement']);
        }
        $weekly = $this->number($fields['collective_weekly_hours'], 'value.collective_weekly_hours', positive: true);
        if (\array_key_exists('minimum_rate', $fields)) {
            $this->percent($fields['minimum_rate'], 'value.minimum_rate');
        }
        if (\array_key_exists('monthly_hours', $fields) !== \array_key_exists('structural_overtime_hours', $fields)) {
            $this->problems[] = 'value : les heures du mois (monthly_hours) et les heures structurelles (structural_overtime_hours) vont ensemble.';
        } elseif (\array_key_exists('monthly_hours', $fields)) {
            $this->monthlyShare($fields['monthly_hours'], 'value.monthly_hours', $weekly);
            $this->monthlyShare($fields['structural_overtime_hours'], 'value.structural_overtime_hours', $weekly?->minus(OvertimeBandsClause::FIRST_HOUR - 1));
            if (\is_string($fields['bands'])) {
                $this->problems[] = 'value.bands : des heures structurelles demandent les tranches de la convention.';
            }
        }
        if (\array_key_exists('annual_quota_hours', $fields)) {
            $this->integer($fields['annual_quota_hours'], 'value.annual_quota_hours', positive: true);
        }
        if (\array_key_exists('replacement_rest', $fields)) {
            $rests = $this->list($fields['replacement_rest'], 'value.replacement_rest') ?? [];
            foreach ($rests as $index => $rest) {
                $this->raisedPercent($rest, 'value.replacement_rest.'.$index);
            }
            if ([] !== $rests && (!\is_array($fields['bands']) || \count($rests) !== \count($fields['bands']))) {
                $this->problems[] = 'value.replacement_rest : un repos par tranche.';
            }
        }
    }

    /** Hours of a month that are so many a week, over 52 weeks and 12 months, to the hundredth (39 a week: 169.00; 4: 17.33). */
    private function monthlyShare(mixed $node, string $path, ?BigDecimal $weekly): void
    {
        $hours = $this->number($node, $path, positive: true);
        if (null === $hours || null === $weekly) {
            return;
        }
        $expected = $weekly->multipliedBy(52)->dividedBy(12, 2, RoundingMode::HalfUp);
        if (!$hours->isEqualTo($expected)) {
            $this->problems[] = \sprintf('%s : %s attendues, l’horaire de la semaine × 52 ÷ 12.', $path, $expected);
        }
    }

    /** The premium of a public holiday worked (3222); or so many days guaranteed a year (1979). */
    private function publicHolidays(mixed $value): void
    {
        if (\is_array($value) && \array_key_exists('guaranteed_days', $value)) {
            $this->guaranteedHolidays($value);

            return;
        }
        $fields = $this->map($value, 'value', ['worked_premium_rate', 'applies_to', 'cumulative_with_overtime']);
        if (null === $fields) {
            return;
        }
        $this->percent($fields['worked_premium_rate'], 'value.worked_premium_rate');
        $this->distinctChoices($fields['applies_to'], 'value.applies_to', ['holiday_on_working_day_exceptional', 'holiday_on_rest_day']);
        $this->boolean($fields['cumulative_with_overtime'], 'value.cumulative_with_overtime');
    }

    /**
     * 1979 (avenant n° 6, art. 6): from a seniority, the public holidays of the year besides 1 May, how many of them are
     * guaranteed, and for each of the two kinds what a day worked and one falling on a rest day give; the seasonal
     * workers' own seniority; the months left to settle the year; a minor apprentice's day worked.
     */
    private function guaranteedHolidays(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['seniority_months', 'seasonal', 'days_besides_may_first', 'guaranteed_days', 'guaranteed', 'ordinary', 'settled_within_months', 'apprentice_minor_worked']);
        if (null === $fields) {
            return;
        }
        $this->integer($fields['seniority_months'], 'value.seniority_months');
        $seasonal = $this->map($fields['seasonal'], 'value.seasonal', ['seniority_months', 'days']);
        if (null !== $seasonal) {
            $this->integer($seasonal['seniority_months'], 'value.seasonal.seniority_months');
            $this->form($seasonal['days'], 'value.seasonal.days', ['prorata_contract_rounded_up']);
        }
        $all = $this->integer($fields['days_besides_may_first'], 'value.days_besides_may_first', positive: true);
        $guaranteed = $this->integer($fields['guaranteed_days'], 'value.guaranteed_days', positive: true);
        if (null !== $all && null !== $guaranteed && $guaranteed > $all) {
            $this->problems[] = 'value.guaranteed_days : pas plus que les jours fériés de l’année (days_besides_may_first).';
        }
        foreach (['guaranteed', 'ordinary'] as $kind) {
            $rights = $this->map($fields[$kind], 'value.'.$kind, ['if_worked', 'on_rest_day']);
            foreach ($rights ?? [] as $case => $right) {
                $this->form($right, 'value.'.$kind.'.'.$case, ['rest_day_or_pay', 'none']);
            }
        }
        $this->integer($fields['settled_within_months'], 'value.settled_within_months', positive: true);
        $this->form($fields['apprentice_minor_worked'], 'value.apprentice_minor_worked', ['doubled_daily_pay']);
    }

    /**
     * `meal_benefit` (1979, art. 35): what a meal is worth, as a multiple of a regulatory value; whether an employee not fed is
     * paid an indemnity; the meals of a short day, then of a longer one.
     */
    private function mealBenefit(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['valuation', 'fed_or_compensated', 'compensatory_indemnity', 'meals_per_day']);
        if (null === $fields) {
            return;
        }
        $valuation = $this->map($fields['valuation'], 'value.valuation', ['regulatory_key', 'multiple']);
        if (null !== $valuation) {
            $this->form($valuation['regulatory_key'], 'value.valuation.regulatory_key', [MealBenefitClause::MINIMUM_GARANTI]);
            $this->integer($valuation['multiple'], 'value.valuation.multiple', positive: true);
        }
        $this->boolean($fields['fed_or_compensated'], 'value.fed_or_compensated');
        $indemnity = $this->map($fields['compensatory_indemnity'], 'value.compensatory_indemnity', ['value', 'subject_to_contributions']);
        if (null !== $indemnity) {
            $this->form($indemnity['value'], 'value.compensatory_indemnity.value', ['same_as_benefit']);
            $this->boolean($indemnity['subject_to_contributions'], 'value.compensatory_indemnity.subject_to_contributions');
        }
        $days = $this->list($fields['meals_per_day'], 'value.meals_per_day');
        if (null === $days) {
            return;
        }
        if (2 !== \count($days)) {
            $this->problems[] = 'value.meals_per_day : une journée courte, puis une journée plus longue.';

            return;
        }
        $limits = [];
        foreach (['max_daily_hours', 'above_daily_hours'] as $index => $bound) {
            $path = 'value.meals_per_day.'.$index;
            $day = $this->map($days[$index], $path, [$bound, 'meals']);
            if (null !== $day) {
                $limits[] = $this->number($day[$bound], $path.'.'.$bound, positive: true);
                $this->integer($day['meals'], $path.'.meals', positive: true);
            }
        }
        if (2 === \count($limits) && null !== $limits[0] && null !== $limits[1] && !$limits[0]->isEqualTo($limits[1])) {
            $this->problems[] = 'value.meals_per_day.1.above_daily_hours : la seconde journée commence où finit la première.';
        }
    }

    /** `percent_of_hours` (2216): the paid break, in percent of the hours of effective work, which it is not. */
    private function paidBreak(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', [PaidBreakClause::PERCENT_OF_HOURS])) {
            return;
        }
        $fields = $this->map($value, 'value', ['form', 'rate', 'worked_time']);
        if (null === $fields) {
            return;
        }
        $this->percent($fields['rate'], 'value.rate');
        if (true === $fields['worked_time']) {
            $this->problems[] = 'value.worked_time : forme pas encore construite (une pause comptée comme travail effectif).';
        } else {
            $this->boolean($fields['worked_time'], 'value.worked_time');
        }
    }

    /**
     * `month_of_base` (2216): a rate of the base pay of the month of reference, on the payslip of the month of payment, once so many
     * months of seniority are reached; past the neutral days of absence, a twelfth of the base pay of the twelve months before.
     */
    private function annualBonus(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', [AnnualBonusClause::MONTH_OF_BASE])) {
            return;
        }
        $fields = $this->map($value, 'value', ['form', 'rate', 'reference_month', 'payment_month', 'seniority_months', 'contract_in_force', 'absences', 'part_time', 'excluded_from_leave_pay']);
        if (null === $fields) {
            return;
        }
        $this->percent($fields['rate'], 'value.rate');
        $months = [];
        foreach (['reference_month', 'payment_month'] as $field) {
            $months[$field] = $this->integer($fields[$field], 'value.'.$field, positive: true);
            if ($months[$field] > 12) {
                $this->problems[] = 'value.'.$field.' : un mois de 1 à 12.';
            }
        }
        if (null !== $months['reference_month'] && null !== $months['payment_month'] && $months['reference_month'] >= $months['payment_month']) {
            $this->problems[] = 'value.reference_month : le mois de base précède, dans l’année, celui du versement.';
        }
        $this->integer($fields['seniority_months'], 'value.seniority_months');
        foreach (['contract_in_force', 'excluded_from_leave_pay'] as $field) {
            if (true !== $fields[$field]) {
                $this->problems[] = \sprintf('value.%s : forme pas encore construite (true attendu).', $field);
            }
        }
        $this->form($fields['part_time'], 'value.part_time', [AnnualBonusClause::AVERAGE_CONTRACT_HOURS]);
        $absences = $this->map($fields['absences'], 'value.absences', ['neutral_days_per_year', 'beyond']);
        if (null !== $absences) {
            $this->integer($absences['neutral_days_per_year'], 'value.absences.neutral_days_per_year');
            $this->form($absences['beyond'], 'value.absences.beyond', [AnnualBonusClause::TWELFTH_OF_BASE_PAY]);
        }
    }

    /**
     * Base `gross` (3222) or `net_guarantee` (787), over rolling months or the calendar year: per category - or for
     * `all` of them -, a waiting period and periods by bands of seniority. `no_carence_when` (2216): the cases without a waiting
     * period; the periods may then keep a share of the net, and the days a work accident adds are the band's (not calculated yet, step 9E.6).
     */
    private function sickPay(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['seniority_months', 'base', 'deduct', 'rolling_months', 'by_category'], ['provident_takes_over_on_day', 'proportional_pay_base', 'no_carence_when', 'work_accident_seniority_months']);
        if (null === $fields) {
            return;
        }
        $this->integer($fields['seniority_months'], 'value.seniority_months');
        $this->form($fields['base'], 'value.base', [SickPayClause::GROSS, SickPayClause::NET_GUARANTEE]);
        $this->distinctChoices($fields['deduct'], 'value.deduct', ['ijss', 'provident']);
        if (\is_string($fields['rolling_months']) && !RegulatoryTree::isNumber($fields['rolling_months'])) {
            $this->form($fields['rolling_months'], 'value.rolling_months', [SickPayClause::CALENDAR_YEAR]);
        } else {
            $this->integer($fields['rolling_months'], 'value.rolling_months', positive: true);
        }
        if (\array_key_exists('provident_takes_over_on_day', $fields)) {
            $this->integer($fields['provident_takes_over_on_day'], 'value.provident_takes_over_on_day', positive: true);
        }
        if (\array_key_exists('proportional_pay_base', $fields)) {
            $this->form($fields['proportional_pay_base'], 'value.proportional_pay_base', ['average_net_12_months']);
        }
        $lifted = \array_key_exists('no_carence_when', $fields);
        if ($lifted) {
            $this->distinctChoices($fields['no_carence_when'], 'value.no_carence_when', SickPayClause::CARENCE_LIFTED);
        }
        if (\array_key_exists('work_accident_seniority_months', $fields)) {
            $this->integer($fields['work_accident_seniority_months'], 'value.work_accident_seniority_months');
        }
        $everybody = \is_array($fields['by_category']) && [SickPayClause::ALL_CATEGORIES] === array_keys($fields['by_category']);
        foreach ($everybody ? $fields['by_category'] : $this->byCategory($fields['by_category'], 'value.by_category', complete: false) as $category => $node) {
            $path = 'value.by_category.'.$category;
            $terms = $this->map($node, $path, ['carence_days', 'bands'], ['carence_counted_in', 'carence_included', 'cap_days_12_months']);
            if (null === $terms) {
                continue;
            }
            $this->integer($terms['carence_days'], $path.'.carence_days');
            if (\array_key_exists('carence_counted_in', $terms)) {
                $this->form($terms['carence_counted_in'], $path.'.carence_counted_in', SickPayClause::CARENCE_COUNTS);
            }
            if (\array_key_exists('carence_included', $terms)) {
                $this->boolean($terms['carence_included'], $path.'.carence_included');
            }
            if (\array_key_exists('cap_days_12_months', $terms)) {
                $this->integer($terms['cap_days_12_months'], $path.'.cap_days_12_months', positive: true);
            }
            foreach ($this->yearBands($terms['bands'], $path.'.bands', ['periods'], fromZero: false, optional: $lifted ? ['work_accident_extra_days'] : []) as $index => $band) {
                if (\array_key_exists('work_accident_extra_days', $band)) {
                    $this->integer($band['work_accident_extra_days'], $path.'.bands.'.$index.'.work_accident_extra_days', positive: true);
                }
                if (!$lifted && SickPayClause::NET_GUARANTEE === $fields['base'] && \is_array($band['periods'])) {
                    $this->wholeNet($band['periods'], $path.'.bands.'.$index.'.periods');
                }
                foreach ($this->list($band['periods'], $path.'.bands.'.$index.'.periods') ?? [] as $rank => $period) {
                    $periodPath = $path.'.bands.'.$index.'.periods.'.$rank;
                    $period = $this->map($period, $periodPath, ['days', 'rate']);
                    if (null !== $period) {
                        $this->integer($period['days'], $periodPath.'.days', positive: true);
                        $this->percent($period['rate'], $periodPath.'.rate');
                    }
                }
            }
        }
    }

    /**
     * A guarantee of the net is the whole of it, over one period: a share of the net, or a second period, is not built.
     *
     * @param array<array-key, mixed> $periods
     */
    private function wholeNet(array $periods, string $path): void
    {
        $rate = 1 === \count($periods) && \is_array($period = reset($periods)) ? $period['rate'] ?? null : null;
        if (!\is_string($rate) || !RegulatoryTree::isNumber($rate) || !BigDecimal::of($rate)->isEqualTo(100)) {
            $this->problems[] = $path.' : une garantie du net a une seule période, à 100.';
        }
    }

    /**
     * `branch_regime: false`: no branch scheme, the dossier's own contracts - required without more (3222), or with the
     * guarantees and the shares the convention imposes (787), which inform and calculate nothing. `branch_regime: true`
     * (1486): a rate per tranche, the least share of the employer, the executives' minimum on tranche 1; or `all_staff` (1979):
     * one rate on tranche 1 for everybody, the employer's share of it, the same executives' minimum; or `non_executives` (2216): one
     * rate on tranches 1 and 2 and each side's part of it, from a seniority on.
     */
    private function provident(mixed $value): void
    {
        if (\is_array($value) && \array_key_exists('rates', $value)) {
            $this->providentBranch($value);

            return;
        }
        if (\is_array($value) && \array_key_exists('all_staff', $value)) {
            $this->providentAllStaff($value);

            return;
        }
        if (\is_array($value) && \array_key_exists('non_executives', $value)) {
            $this->providentNonExecutives($value);

            return;
        }
        if (\is_array($value) && !\array_key_exists('company_contract', $value) && \array_key_exists('guarantees', $value)) {
            $this->providentGuarantees($value);

            return;
        }
        $fields = $this->map($value, 'value', ['branch_regime', 'company_contract']);
        if (null === $fields) {
            return;
        }
        if (true === $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : forme pas encore construite (un régime de branche).';
        } elseif (false !== $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : true ou false.';
        }
        $this->form($fields['company_contract'], 'value.company_contract', ['required']);
    }

    private function providentBranch(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['branch_regime', 'rates', 'employer_percent_min', 'executives_minimum']);
        if (null === $fields) {
            return;
        }
        if (true !== $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : des taux de branche demandent true.';
        }
        $rates = $this->map($fields['rates'], 'value.rates', ['tranche_1', 'tranche_2']);
        foreach ($rates ?? [] as $tranche => $rate) {
            $this->percent($rate, 'value.rates.'.$tranche);
        }
        $this->percent($fields['employer_percent_min'], 'value.employer_percent_min');
        $this->executivesMinimum($fields['executives_minimum']);
    }

    private function executivesMinimum(mixed $node): void
    {
        $executives = $this->map($node, 'value.executives_minimum', ['base', 'employer_rate']);
        if (null !== $executives) {
            $this->form($executives['base'], 'value.executives_minimum.base', ['tranche_1']);
            $this->percent($executives['employer_rate'], 'value.executives_minimum.employer_rate');
        }
    }

    private function providentNonExecutives(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['branch_regime', 'seniority_months', 'non_executives', 'executives_minimum']);
        if (null === $fields) {
            return;
        }
        if (true !== $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : des taux de branche demandent true.';
        }
        $this->integer($fields['seniority_months'], 'value.seniority_months');
        $terms = $this->map($fields['non_executives'], 'value.non_executives', ['base', 'rate', 'employer_rate', 'employee_rate']);
        if (null !== $terms) {
            $this->form($terms['base'], 'value.non_executives.base', ['tranches_1_2']);
            $before = \count($this->problems);
            foreach (['rate', 'employer_rate', 'employee_rate'] as $field) {
                $this->percent($terms[$field], 'value.non_executives.'.$field);
            }
            if ($before === \count($this->problems) && \is_string($terms['rate']) && \is_string($terms['employer_rate']) && \is_string($terms['employee_rate'])
                && !BigDecimal::of($terms['employer_rate'])->plus($terms['employee_rate'])->isEqualTo($terms['rate'])) {
                $this->problems[] = 'value.non_executives.rate : la somme des parts de l’employeur et du salarié.';
            }
        }
        $this->executivesMinimum($fields['executives_minimum']);
    }

    private function providentAllStaff(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['branch_regime', 'all_staff', 'executives_minimum']);
        if (null === $fields) {
            return;
        }
        if (true !== $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : des taux de branche demandent true.';
        }
        $staff = $this->map($fields['all_staff'], 'value.all_staff', ['base', 'rate', 'employer_percent']);
        if (null !== $staff) {
            $this->form($staff['base'], 'value.all_staff.base', ['tranche_1']);
            $this->percent($staff['rate'], 'value.all_staff.rate');
            $this->percent($staff['employer_percent'], 'value.all_staff.employer_percent');
        }
        $this->executivesMinimum($fields['executives_minimum']);
    }

    /**
     * `percent_of_minimum` (1486): the shares of the three years of contract, by age, then by category of the job aimed at
     * from 18. `percent_of_grid_by_year` (1979): the same by age alone, on the level of the grid each year of contract has.
     */
    private function apprenticePay(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['percent_of_minimum', ApprenticePayClause::GRID_BY_YEAR])) {
            return;
        }
        if (\is_array($value) && ApprenticePayClause::GRID_BY_YEAR === ($value['form'] ?? null)) {
            $fields = $this->map($value, 'value', ['form', 'levels', 'under_18', 'from_18', 'from_21', 'from_26']);
            if (null === $fields) {
                return;
            }
            $levels = $this->list($fields['levels'], 'value.levels') ?? [];
            foreach ($levels as $index => $level) {
                \is_string($level) ? $this->level($level, 'value.levels.'.$index) : $this->problems[] = 'value.levels.'.$index.' : un mot attendu.';
            }
            if ([] !== $levels && 3 !== \count($levels)) {
                $this->problems[] = 'value.levels : trois niveaux, un par année de contrat.';
            }
            foreach (['under_18', 'from_18', 'from_21', 'from_26'] as $age) {
                $this->threeShares($fields[$age], 'value.'.$age);
            }

            return;
        }
        $fields = $this->map($value, 'value', ['form', 'under_18', 'from_18', 'from_21']);
        if (null === $fields) {
            return;
        }
        $years = ['value.under_18' => $fields['under_18']];
        foreach (['from_18', 'from_21'] as $age) {
            foreach ($this->byCategory($fields[$age], 'value.'.$age, complete: true) as $category => $node) {
                $years['value.'.$age.'.'.$category] = $node;
            }
        }
        foreach ($years as $path => $node) {
            $this->threeShares($node, $path);
        }
    }

    private function threeShares(mixed $node, string $path): void
    {
        $shares = $this->list($node, $path);
        if (null !== $shares && 3 !== \count($shares)) {
            $this->problems[] = $path.' : trois taux, un par année de contrat.';
        }
        foreach ($shares ?? [] as $index => $share) {
            $this->percent($share, $path.'.'.$index);
        }
    }

    /** `health` (1486): a branch scheme whose contribution was not read (null), and the least share of the employer. */
    private function health(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['branch_regime', 'contribution', 'employer_percent_min']);
        if (null === $fields) {
            return;
        }
        if (true !== $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : forme pas encore construite (sans régime de branche).';
        }
        if (null !== $fields['contribution']) {
            $this->problems[] = 'value.contribution : forme pas encore construite (une cotisation écrite).';
        }
        $this->percent($fields['employer_percent_min'], 'value.employer_percent_min');
    }

    private function providentGuarantees(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['branch_regime', 'seniority_months', 'employee_share', 'executives_extra', 'guarantees']);
        if (null === $fields) {
            return;
        }
        if (true === $fields['branch_regime']) {
            $this->problems[] = 'value.branch_regime : forme pas encore construite (un régime de branche).';
        } else {
            $this->boolean($fields['branch_regime'], 'value.branch_regime');
        }
        $this->integer($fields['seniority_months'], 'value.seniority_months');
        $this->percent($fields['employee_share'], 'value.employee_share');
        $extra = $this->map($fields['executives_extra'], 'value.executives_extra', ['base', 'employer_rate']);
        if (null !== $extra) {
            $this->form($extra['base'], 'value.executives_extra.base', ['tranche_1']);
            $this->percent($extra['employer_rate'], 'value.executives_extra.employer_rate');
        }
        $guarantees = $this->map($fields['guarantees'], 'value.guarantees', ['death_capital_months', 'death_per_child_months', 'incapacity_from_day', 'incapacity_rate_gross']);
        if (null !== $guarantees) {
            foreach (['death_capital_months', 'death_per_child_months', 'incapacity_from_day'] as $field) {
                $this->integer($guarantees[$field], 'value.guarantees.'.$field, positive: true);
            }
            $this->percent($guarantees['incapacity_rate_gross'], 'value.guarantees.incapacity_rate_gross');
        }
    }

    /** Per category: months, and the months of one renewal; `until_coefficient` says the last coefficient of the category's grid it holds for (787). Or a list of ranges of coefficients, each with its months (1486). `not_renewable_levels` (1979): the levels of the category whose trial is not renewed. `months_by_agreement` (2216): the longest trial the contract may agree on. */
    private function trialPeriod(mixed $value): void
    {
        foreach ($this->byCategory($value, 'value', complete: true) as $category => $node) {
            $path = 'value.'.$category;
            if (\is_array($node) && [] !== $node && array_is_list($node)) {
                $this->trialRanges($node, $path);
                continue;
            }
            $terms = $this->map($node, $path, ['months', 'renewal_months'], ['until_coefficient', 'not_renewable_levels', 'months_by_agreement']);
            if (null !== $terms) {
                $months = $this->integer($terms['months'], $path.'.months', positive: true);
                $this->integer($terms['renewal_months'], $path.'.renewal_months');
                if (\array_key_exists('months_by_agreement', $terms)) {
                    $agreed = $this->integer($terms['months_by_agreement'], $path.'.months_by_agreement', positive: true);
                    if (null !== $agreed && null !== $months && $agreed <= $months) {
                        $this->problems[] = $path.'.months_by_agreement : plus long que l’essai lui-même.';
                    }
                }
                if (\array_key_exists('until_coefficient', $terms)) {
                    $this->integer($terms['until_coefficient'], $path.'.until_coefficient', positive: true);
                }
                if (\array_key_exists('not_renewable_levels', $terms)) {
                    $this->distinctChoices($terms['not_renewable_levels'], $path.'.not_renewable_levels', $this->levels);
                }
            }
        }
    }

    /**
     * The first range has no lower bound, the last no upper one, each starts above the end of the one before: the grid has no
     * coefficient in between.
     *
     * @param list<mixed> $ranges
     */
    private function trialRanges(array $ranges, string $path): void
    {
        $until = 0;
        foreach ($ranges as $index => $node) {
            $rangePath = $path.'.'.$index;
            $bounds = [...(0 === $index ? [] : ['from_coefficient']), ...(array_key_last($ranges) === $index ? [] : ['until_coefficient'])];
            $range = $this->map($node, $rangePath, ['months', 'renewal_months', ...$bounds]);
            if (null === $range) {
                return;
            }
            $this->integer($range['months'], $rangePath.'.months', positive: true);
            $this->integer($range['renewal_months'], $rangePath.'.renewal_months');
            foreach ($bounds as $bound) {
                $coefficient = $this->integer($range[$bound], $rangePath.'.'.$bound, positive: true);
                if (null !== $coefficient && $coefficient <= $until) {
                    $this->problems[] = $rangePath.'.'.$bound.' : les plages de coefficients sont croissantes.';
                }
                $until = $coefficient ?? $until;
            }
        }
    }

    /** Per category and ground (dismissal, resignation, and a voluntary retirement's own when the text writes one): months, or calendar days (1979), by seniority in months; the longest of it and the law's in a dismissal. `from_coefficient` (1486): one notice from a coefficient on, whatever the seniority. `mandatory_retirement` (1486): the notice of a mise à la retraite from an age on. */
    private function notice(mixed $value): void
    {
        if (!\is_array($value) || array_is_list($value)) {
            $this->problems[] = 'value : un tableau de champs.';

            return;
        }
        if (!\array_key_exists('rule', $value)) {
            $this->problems[] = 'value.rule : champ obligatoire.';
        } else {
            $this->form($value['rule'], 'value.rule', ['longest_with_legal']);
        }
        unset($value['rule']);
        foreach ($this->byCategory($value, 'value', complete: true) as $category => $node) {
            $path = 'value.'.$category;
            $grounds = $this->map($node, $path, ['dismissal', 'resignation'], ['retirement', 'from_coefficient', 'mandatory_retirement']);
            if (null === $grounds) {
                continue;
            }
            if (\array_key_exists('from_coefficient', $grounds)) {
                $threshold = $this->map($grounds['from_coefficient'], $path.'.from_coefficient', ['coefficient', 'months']);
                if (null !== $threshold) {
                    $this->integer($threshold['coefficient'], $path.'.from_coefficient.coefficient', positive: true);
                    $this->number($threshold['months'], $path.'.from_coefficient.months', positive: true);
                }
                unset($grounds['from_coefficient']);
            }
            if (\array_key_exists('mandatory_retirement', $grounds)) {
                $threshold = $this->map($grounds['mandatory_retirement'], $path.'.mandatory_retirement', ['from_age', 'months']);
                if (null !== $threshold) {
                    $this->integer($threshold['from_age'], $path.'.mandatory_retirement.from_age', positive: true);
                    $this->number($threshold['months'], $path.'.mandatory_retirement.months', positive: true);
                }
                unset($grounds['mandatory_retirement']);
            }
            foreach ($grounds as $ground => $steps) {
                $stepsPath = $path.'.'.$ground;
                $previous = null;
                foreach ($this->list($steps, $stepsPath) ?? [] as $index => $step) {
                    $stepPath = $stepsPath.'.'.$index;
                    $unit = \is_array($step) && \array_key_exists('days', $step) ? 'days' : 'months';
                    $step = $this->map($step, $stepPath, ['from_months', $unit]);
                    if (null === $step) {
                        continue;
                    }
                    $from = $this->integer($step['from_months'], $stepPath.'.from_months');
                    'days' === $unit ? $this->integer($step['days'], $stepPath.'.days', positive: true) : $this->number($step['months'], $stepPath.'.months', positive: true);
                    if (0 === $index && null !== $from && 0 !== $from) {
                        $this->problems[] = $stepPath.'.from_months : la première durée vaut dès 0 mois d’ancienneté.';
                    }
                    if (null !== $from && null !== $previous && $from <= $previous) {
                        $this->problems[] = $stepPath.'.from_months : les seuils d’ancienneté sont croissants.';
                    }
                    $previous = $from ?? $previous;
                }
            }
        }
    }

    /** `all_categories`, or each category its own (1486): a threshold, bands of months per year, a cap (null: none), on the best of 1/12 of twelve months or 1/3 of three (3222), the law's reference salary (787) or the average of twelve months (1486). `bands_by_total_seniority` (1486): one rate for every year, by the whole seniority. `form: legal` (1979): the law's indemnity, nothing else. 2216's cadres have a rate of their own below five years and so much a year beyond forty; `economic_dismissal_extra`: what an economic dismissal adds from an age on (neither is calculated yet, step 9E.6). */
    private function dismissalIndemnity(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', [])) {
            return;
        }
        if (\is_array($value) && [] !== array_intersect($this->categories, array_map(strval(...), array_keys($value)))) {
            $this->form($value['rule'] ?? null, 'value.rule', ['highest_with_legal']);
            unset($value['rule']);
            foreach ($this->byCategory($value, 'value', complete: true) as $category => $node) {
                $this->dismissalTerms($node, 'value.'.$category);
            }

            return;
        }
        $fields = $this->map($value, 'value', ['all_categories', 'rule']);
        if (null === $fields) {
            return;
        }
        $this->form($fields['rule'], 'value.rule', ['highest_with_legal']);
        $this->dismissalTerms($fields['all_categories'], 'value.all_categories');
    }

    private function dismissalTerms(mixed $node, string $path): void
    {
        if (\is_array($node) && \array_key_exists('form', $node)) {
            if ($this->form($node['form'], $path.'.form', [DismissalIndemnityClause::LEGAL])) {
                $this->economicExtra($this->map($node, $path, ['form'], ['economic_dismissal_extra']), $path);
            }

            return;
        }
        $bands = \is_array($node) && \array_key_exists('bands_by_total_seniority', $node) ? 'bands_by_total_seniority' : 'bands';
        $terms = $this->map($node, $path, ['seniority_months', $bands, 'cap_months', 'reference'], ['below_5_years', 'beyond_40_years', 'economic_dismissal_extra']);
        if (null === $terms) {
            return;
        }
        $this->economicExtra($terms, $path);
        $below = \array_key_exists('below_5_years', $terms) ? $this->map($terms['below_5_years'], $path.'.below_5_years', ['months_per_year']) : null;
        if (null !== $below) {
            $this->number($below['months_per_year'], $path.'.below_5_years.months_per_year', positive: true);
        }
        $beyond = \array_key_exists('beyond_40_years', $terms) ? $this->map($terms['beyond_40_years'], $path.'.beyond_40_years', ['months_per_year', 'outside_cap']) : null;
        if (null !== $beyond) {
            $this->number($beyond['months_per_year'], $path.'.beyond_40_years.months_per_year', positive: true);
            $this->boolean($beyond['outside_cap'], $path.'.beyond_40_years.outside_cap');
        }
        $this->integer($terms['seniority_months'], $path.'.seniority_months');
        if (null !== $terms['cap_months']) {
            $this->number($terms['cap_months'], $path.'.cap_months', positive: true);
        }
        $this->form($terms['reference'], $path.'.reference', ['best_of_12_or_3', 'legal', AgreementSeverance::AVERAGE_12_MONTHS]);
        foreach ($this->yearBands($terms[$bands], $path.'.'.$bands, ['months_per_year'], fromZero: true) as $index => $band) {
            $this->number($band['months_per_year'], $path.'.'.$bands.'.'.$index.'.months_per_year', positive: true);
        }
    }

    /** @param array<string, mixed>|null $terms */
    private function economicExtra(?array $terms, string $path): void
    {
        $extra = null !== $terms && \array_key_exists('economic_dismissal_extra', $terms) ? $this->map($terms['economic_dismissal_extra'], $path.'.economic_dismissal_extra', ['from_age', 'percent']) : null;
        if (null !== $extra) {
            $this->integer($extra['from_age'], $path.'.economic_dismissal_extra.from_age', positive: true);
            $this->percent($extra['percent'], $path.'.economic_dismissal_extra.percent');
        }
    }

    /** Departure by thresholds (the last one reached, 3222) or a base and so much a year (787); mandatory retirement = the legal dismissal indemnity, or the convention's (1486). `categories` (1979): the only ones it is for, the law's holding for the others. `bands_by_category` (2216): so much a year by bands of seniority, with a cap (not calculated yet, step 9E.6). */
    private function retirementIndemnity(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['departure', 'mandatory', 'rule'], ['categories']);
        if (null === $fields) {
            return;
        }
        if (\array_key_exists('categories', $fields)) {
            $this->distinctChoices($fields['categories'], 'value.categories', $this->categories);
        }
        $this->form($fields['rule'], 'value.rule', ['highest_with_legal']);
        $mandatory = $this->map($fields['mandatory'], 'value.mandatory', ['form']);
        if (null !== $mandatory) {
            $this->form($mandatory['form'], 'value.mandatory.form', ['legal_dismissal', 'conventional_dismissal']);
        }
        if (!$this->formFirst($fields['departure'], 'value.departure', ['thresholds', 'base_plus_per_year', RetirementIndemnityClause::BANDS_BY_CATEGORY])) {
            return;
        }
        if (\is_array($fields['departure']) && RetirementIndemnityClause::BANDS_BY_CATEGORY === ($fields['departure']['form'] ?? null)) {
            $departure = $this->map($fields['departure'], 'value.departure', ['form', 'reference', ...$this->categories]);
            if (null === $departure) {
                return;
            }
            $this->form($departure['reference'], 'value.departure.reference', ['best_of_12_or_3']);
            foreach ($this->categories as $category) {
                $path = 'value.departure.'.$category;
                $terms = $this->map($departure[$category], $path, ['seniority_years_min', 'bands', 'cap_months']);
                if (null === $terms) {
                    continue;
                }
                $this->integer($terms['seniority_years_min'], $path.'.seniority_years_min');
                $this->number($terms['cap_months'], $path.'.cap_months', positive: true);
                foreach ($this->yearBands($terms['bands'], $path.'.bands', ['months_per_year'], fromZero: true) as $index => $band) {
                    $this->number($band['months_per_year'], $path.'.bands.'.$index.'.months_per_year', positive: true);
                }
            }

            return;
        }
        if (\is_array($fields['departure']) && 'base_plus_per_year' === ($fields['departure']['form'] ?? null)) {
            $departure = $this->map($fields['departure'], 'value.departure', ['form', 'seniority_years_min', 'base_months', 'per_year_months', 'per_year_from'], ['reference']);
            if (null === $departure) {
                return;
            }
            if (\array_key_exists('reference', $departure)) {
                $this->form($departure['reference'], 'value.departure.reference', [AgreementSeverance::AVERAGE_12_MONTHS]);
            }
            $minimum = $this->integer($departure['seniority_years_min'], 'value.departure.seniority_years_min');
            $from = $this->integer($departure['per_year_from'], 'value.departure.per_year_from', positive: true);
            $this->number($departure['base_months'], 'value.departure.base_months', positive: true);
            $this->number($departure['per_year_months'], 'value.departure.per_year_months', positive: true);
            if (null !== $minimum && null !== $from && $from <= $minimum) {
                $this->problems[] = 'value.departure.per_year_from : une année ne compte en plus qu’après le seuil d’ancienneté.';
            }

            return;
        }
        $departure = $this->map($fields['departure'], 'value.departure', ['form', 'seniority_years_min', 'thresholds']);
        if (null === $departure) {
            return;
        }
        $this->integer($departure['seniority_years_min'], 'value.departure.seniority_years_min');
        $previousYears = null;
        $previousMonths = null;
        foreach ($this->list($departure['thresholds'], 'value.departure.thresholds') ?? [] as $index => $threshold) {
            $path = 'value.departure.thresholds.'.$index;
            $threshold = $this->map($threshold, $path, ['years', 'months']);
            if (null === $threshold) {
                continue;
            }
            $years = $this->integer($threshold['years'], $path.'.years', positive: true);
            $months = $this->number($threshold['months'], $path.'.months', positive: true);
            if (null !== $years && null !== $previousYears && $years <= $previousYears) {
                $this->problems[] = $path.'.years : les seuils sont croissants.';
            }
            if (null !== $months && null !== $previousMonths && $months->isLessThan($previousMonths)) {
                $this->problems[] = $path.'.months : l’indemnité ne baisse pas d’un seuil au suivant.';
            }
            $previousYears = $years ?? $previousYears;
            $previousMonths = $months ?? $previousMonths;
        }
    }

    /**
     * Bands of seniority in years: `from_years`, `to_years` (null for the last, open one), each
     * starting where the one before ends.
     *
     * @param list<string> $fields   the band's own fields, besides its bounds
     * @param list<string> $optional those it may do without
     *
     * @return array<int, array<string, mixed>> the bands whose fields are all there, by index
     */
    private function yearBands(mixed $node, string $path, array $fields, bool $fromZero, array $optional = []): array
    {
        $read = [];
        $items = $this->list($node, $path) ?? [];
        $previousTo = false;
        foreach ($items as $index => $item) {
            $bandPath = $path.'.'.$index;
            $band = $this->map($item, $bandPath, ['from_years', 'to_years', ...$fields], $optional);
            if (null === $band) {
                continue;
            }
            $read[$index] = $band;
            $from = $this->integer($band['from_years'], $bandPath.'.from_years');
            $to = null === $band['to_years'] ? null : $this->integer($band['to_years'], $bandPath.'.to_years', positive: true);
            if (0 === $index && $fromZero && null !== $from && 0 !== $from) {
                $this->problems[] = $bandPath.'.from_years : la première tranche commence à 0 an.';
            }
            if (null !== $from && null !== $to && $to <= $from) {
                $this->problems[] = $bandPath.'.to_years : une tranche finit après son début.';
            }
            if (false !== $previousTo && $previousTo !== $from) {
                $this->problems[] = $bandPath.'.from_years : une tranche commence où finit la précédente.';
            }
            if (null === $band['to_years'] && $index !== array_key_last($items)) {
                $this->problems[] = $bandPath.'.to_years : seule la dernière tranche est ouverte (null).';
            }
            if (null !== $band['to_years'] && $index === array_key_last($items)) {
                $this->problems[] = $bandPath.'.to_years : la dernière tranche est ouverte (null).';
            }
            $previousTo = $to;
        }

        return $read;
    }

    /**
     * A map keyed by the convention's categories.
     *
     * @return array<string, mixed>
     */
    private function byCategory(mixed $node, string $path, bool $complete): array
    {
        $map = $this->map($node, $path);
        if (null === $map) {
            return [];
        }
        $read = [];
        foreach ($map as $code => $child) {
            if (!\in_array((string) $code, $this->categories, true)) {
                $this->problems[] = \sprintf('%s.%s : catégorie inconnue de la convention.', $path, $code);
                continue;
            }
            $read[(string) $code] = $child;
        }
        if ($complete) {
            foreach (array_diff($this->categories, array_map(strval(...), array_keys($map))) as $missing) {
                $this->problems[] = \sprintf('%s : la catégorie « %s » manque.', $path, $missing);
            }
        }

        return $read;
    }

    /**
     * The `form` of a map, read before its other fields: a form not built yet is the one fault named.
     * A map without `form` passes here (map() names what it misses); $known empty: the type has no
     * form field yet, so any form is one not built.
     *
     * @param list<string> $known
     */
    private function formFirst(mixed $node, string $path, array $known): bool
    {
        if (!\is_array($node) || !\array_key_exists('form', $node)) {
            return true;
        }

        return $this->form($node['form'], $path.'.form', $known);
    }

    /**
     * A map of fields; when $required is given, exactly those and the $optional ones (a missing
     * required field and an unknown one are faults).
     *
     * @param list<string> $required
     * @param list<string> $optional
     *
     * @return array<string, mixed>|null
     */
    private function map(mixed $node, string $path, array $required = [], array $optional = []): ?array
    {
        if (!\is_array($node) || [] === $node || array_is_list($node)) {
            $this->problems[] = $path.' : un tableau de champs.';

            return null;
        }
        $map = [];
        foreach ($node as $name => $child) {
            $map[(string) $name] = $child;
        }
        if ([] === $required) {
            return $map;
        }
        $complete = true;
        foreach ($required as $field) {
            if (!\array_key_exists($field, $map)) {
                $this->problems[] = \sprintf('%s.%s : champ obligatoire.', $path, $field);
                $complete = false;
            }
        }
        foreach (array_diff(array_keys($map), $required, $optional) as $unknown) {
            $this->problems[] = \sprintf('%s.%s : champ inconnu (forme pas encore construite).', $path, $unknown);
            $complete = false;
        }

        return $complete ? $map : null;
    }

    /** @return list<mixed>|null */
    private function list(mixed $node, string $path): ?array
    {
        if (!\is_array($node) || [] === $node || !array_is_list($node)) {
            $this->problems[] = $path.' : une liste non vide.';

            return null;
        }

        return $node;
    }

    /**
     * A word of a closed list. An unknown one is a form not built yet.
     *
     * @param list<string> $known
     */
    private function form(mixed $node, string $path, array $known): bool
    {
        if (!\is_string($node) || '' === $node) {
            $this->problems[] = $path.' : un mot attendu.';

            return false;
        }
        if (!\in_array($node, $known, true)) {
            $this->problems[] = \sprintf('%s : forme pas encore construite « %s ».', $path, $node);

            return false;
        }

        return true;
    }

    /** @param list<string> $known */
    private function distinctChoices(mixed $node, string $path, array $known): void
    {
        $items = $this->list($node, $path);
        if (null === $items) {
            return;
        }
        foreach ($items as $index => $item) {
            $this->form($item, $path.'.'.$index, $known);
        }
        if (\count($items) !== \count(array_unique(array_filter($items, \is_string(...))))) {
            $this->problems[] = $path.' : un élément n’y figure qu’une fois.';
        }
    }

    private function level(string $code, string $path): bool
    {
        if (!\in_array($code, $this->levels, true)) {
            $this->problems[] = $path.' : niveau inconnu de la grille.';

            return false;
        }

        return true;
    }

    private function number(mixed $node, string $path, bool $positive = false): ?BigDecimal
    {
        if (!\is_string($node) || !RegulatoryTree::isNumber($node)) {
            $this->problems[] = $path.' : un nombre attendu.';

            return null;
        }
        $number = BigDecimal::of($node);
        if ($number->isNegative() || ($positive && $number->isZero())) {
            $this->problems[] = $path.($positive ? ' : un nombre positif.' : ' : un nombre positif ou nul.');

            return null;
        }

        return $number;
    }

    /** An amount in euros and cents; an hour's rate may have a third decimal (2216: 13,608 €). */
    private function money(mixed $node, string $path, bool $positive, int $scale = 2): ?BigDecimal
    {
        $amount = $this->number($node, $path, $positive);
        if (null !== $amount && $amount->getScale() > $scale) {
            $this->problems[] = $path.(2 === $scale ? ' : un montant en euros a deux décimales au plus.' : \sprintf(' : un taux en euros a %d décimales au plus.', $scale));

            return null;
        }

        return $amount;
    }

    /** A rate in percent (« 20.00 » = 20 %), above 0 and at most 100. */
    private function percent(mixed $node, string $path): void
    {
        $rate = $this->number($node, $path, positive: true);
        if (null !== $rate && $rate->isGreaterThan(100)) {
            $this->problems[] = $path.' : un taux en pourcentage, 100 au plus.';
        }
    }

    /** What a minimum is raised to, in percent of it (« 115.00 »): 100 at least, 200 at most. */
    private function raisedPercent(mixed $node, string $path): void
    {
        $percent = $this->number($node, $path, positive: true);
        if (null !== $percent && ($percent->isLessThan(100) || $percent->isGreaterThan(200))) {
            $this->problems[] = $path.' : un minimum majoré, de 100 à 200 % du minimum.';
        }
    }

    private function integer(mixed $node, string $path, bool $positive = false): ?int
    {
        if (!\is_string($node) || 1 !== preg_match('/^(0|[1-9][0-9]{0,5})$/', $node)) {
            $this->problems[] = $path.' : un nombre entier attendu.';

            return null;
        }
        $integer = (int) $node;
        if ($positive && 0 === $integer) {
            $this->problems[] = $path.' : un nombre entier positif.';

            return null;
        }

        return $integer;
    }

    private function boolean(mixed $node, string $path): void
    {
        if (!\is_bool($node)) {
            $this->problems[] = $path.' : true ou false.';
        }
    }

    /** @return list<int>|null */
    private function increasingIntegers(mixed $node, string $path): ?array
    {
        $items = $this->list($node, $path);
        if (null === $items) {
            return null;
        }
        $read = [];
        foreach ($items as $index => $item) {
            $integer = $this->integer($item, $path.'.'.$index, positive: true);
            if (null === $integer) {
                return null;
            }
            if ([] !== $read && $integer <= $read[\count($read) - 1]) {
                $this->problems[] = $path.'.'.$index.' : les seuils sont croissants.';

                return null;
            }
            $read[] = $integer;
        }

        return $read;
    }
}
