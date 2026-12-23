<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\Clause\HolidayBonusClause;
use App\Service\Payroll\Agreement\Clause\OvertimeBandsClause;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\Clause\WorkingTimeModality;
use App\Service\Regulatory\RegulatoryTree;
use Brick\Math\BigDecimal;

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
     * `annual_points` (787): a year's minimum from the level's coefficient.
     */
    private function minimumWage(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['monthly_amount', 'annual_points'])) {
            return;
        }
        if (\is_array($value) && 'annual_points' === ($value['form'] ?? null)) {
            $this->annualPoints($value);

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
        $amounts = $this->map($fields['amounts'], 'value.amounts');
        if (null === $amounts) {
            return;
        }
        foreach ($amounts as $code => $amount) {
            if ($this->level((string) $code, 'value.amounts.'.$code)) {
                $this->money($amount, 'value.amounts.'.$code, positive: true);
            }
        }
        foreach (array_diff($this->levels, array_map(strval(...), array_keys($amounts))) as $missing) {
            $this->problems[] = \sprintf('value.amounts : le niveau « %s » de la grille n’a pas de minimum.', $missing);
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
     * payslip. Or the convention's own bands (787): one after the other from the 36th hour, the last one possibly open.
     */
    private function overtimeBands(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['collective_weekly_hours', 'bands'], ['minimum_rate', 'payment']);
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
        $this->number($fields['collective_weekly_hours'], 'value.collective_weekly_hours', positive: true);
        if (\array_key_exists('minimum_rate', $fields)) {
            $this->percent($fields['minimum_rate'], 'value.minimum_rate');
        }
    }

    /** The premium of a public holiday worked. */
    private function publicHolidays(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['worked_premium_rate', 'applies_to', 'cumulative_with_overtime']);
        if (null === $fields) {
            return;
        }
        $this->percent($fields['worked_premium_rate'], 'value.worked_premium_rate');
        $this->distinctChoices($fields['applies_to'], 'value.applies_to', ['holiday_on_working_day_exceptional', 'holiday_on_rest_day']);
        $this->boolean($fields['cumulative_with_overtime'], 'value.cumulative_with_overtime');
    }

    /**
     * Base `gross` (3222) or `net_guarantee` (787), over rolling months or the calendar year: per category - or for
     * `all` of them -, a waiting period and periods by bands of seniority.
     */
    private function sickPay(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['seniority_months', 'base', 'deduct', 'rolling_months', 'by_category'], ['provident_takes_over_on_day', 'proportional_pay_base']);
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
            foreach ($this->yearBands($terms['bands'], $path.'.bands', ['periods'], fromZero: false) as $index => $band) {
                if (SickPayClause::NET_GUARANTEE === $fields['base'] && \is_array($band['periods'])) {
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
     * (1486): a rate per tranche, the least share of the employer, the executives' minimum on tranche 1.
     */
    private function provident(mixed $value): void
    {
        if (\is_array($value) && \array_key_exists('rates', $value)) {
            $this->providentBranch($value);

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
        $executives = $this->map($fields['executives_minimum'], 'value.executives_minimum', ['base', 'employer_rate']);
        if (null !== $executives) {
            $this->form($executives['base'], 'value.executives_minimum.base', ['tranche_1']);
            $this->percent($executives['employer_rate'], 'value.executives_minimum.employer_rate');
        }
    }

    /** `percent_of_minimum` (1486): the shares of the three years of contract, by age, then by category of the job aimed at from 18. */
    private function apprenticePay(mixed $value): void
    {
        if (!$this->formFirst($value, 'value', ['percent_of_minimum'])) {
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
            $shares = $this->list($node, $path);
            if (null !== $shares && 3 !== \count($shares)) {
                $this->problems[] = $path.' : trois taux, un par année de contrat.';
            }
            foreach ($shares ?? [] as $index => $share) {
                $this->percent($share, $path.'.'.$index);
            }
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

    /** Per category: months, and the months of one renewal; `until_coefficient` says the last coefficient of the category's grid it holds for (787). Or a list of ranges of coefficients, each with its months (1486). */
    private function trialPeriod(mixed $value): void
    {
        foreach ($this->byCategory($value, 'value', complete: true) as $category => $node) {
            $path = 'value.'.$category;
            if (\is_array($node) && [] !== $node && array_is_list($node)) {
                $this->trialRanges($node, $path);
                continue;
            }
            $terms = $this->map($node, $path, ['months', 'renewal_months'], ['until_coefficient']);
            if (null !== $terms) {
                $this->integer($terms['months'], $path.'.months', positive: true);
                $this->integer($terms['renewal_months'], $path.'.renewal_months');
                if (\array_key_exists('until_coefficient', $terms)) {
                    $this->integer($terms['until_coefficient'], $path.'.until_coefficient', positive: true);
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

    /** Per category and ground (dismissal, resignation, and a voluntary retirement's own when the text writes one): months by seniority in months; the longest of it and the law's in a dismissal. `from_coefficient` (1486): one notice from a coefficient on, whatever the seniority. `mandatory_retirement` (1486): the notice of a mise à la retraite from an age on. */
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
                    $step = $this->map($step, $stepPath, ['from_months', 'months']);
                    if (null === $step) {
                        continue;
                    }
                    $from = $this->integer($step['from_months'], $stepPath.'.from_months');
                    $this->number($step['months'], $stepPath.'.months', positive: true);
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

    /** `all_categories`, or each category its own (1486): a threshold, bands of months per year, a cap (null: none), on the best of 1/12 of twelve months or 1/3 of three (3222), the law's reference salary (787) or the average of twelve months (1486). `bands_by_total_seniority` (1486): one rate for every year, by the whole seniority. */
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
        $bands = \is_array($node) && \array_key_exists('bands_by_total_seniority', $node) ? 'bands_by_total_seniority' : 'bands';
        $terms = $this->map($node, $path, ['seniority_months', $bands, 'cap_months', 'reference']);
        if (null === $terms) {
            return;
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

    /** Departure by thresholds (the last one reached, 3222) or a base and so much a year (787); mandatory retirement = the legal dismissal indemnity, or the convention's (1486). */
    private function retirementIndemnity(mixed $value): void
    {
        $fields = $this->map($value, 'value', ['departure', 'mandatory', 'rule']);
        if (null === $fields) {
            return;
        }
        $this->form($fields['rule'], 'value.rule', ['highest_with_legal']);
        $mandatory = $this->map($fields['mandatory'], 'value.mandatory', ['form']);
        if (null !== $mandatory) {
            $this->form($mandatory['form'], 'value.mandatory.form', ['legal_dismissal', 'conventional_dismissal']);
        }
        if (!$this->formFirst($fields['departure'], 'value.departure', ['thresholds', 'base_plus_per_year'])) {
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
     * @param list<string> $fields the band's own fields, besides its bounds
     *
     * @return array<int, array<string, mixed>> the bands whose fields are all there, by index
     */
    private function yearBands(mixed $node, string $path, array $fields, bool $fromZero): array
    {
        $read = [];
        $items = $this->list($node, $path) ?? [];
        $previousTo = false;
        foreach ($items as $index => $item) {
            $bandPath = $path.'.'.$index;
            $band = $this->map($item, $bandPath, ['from_years', 'to_years', ...$fields]);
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

    private function money(mixed $node, string $path, bool $positive): ?BigDecimal
    {
        $amount = $this->number($node, $path, $positive);
        if (null !== $amount && $amount->getScale() > 2) {
            $this->problems[] = $path.' : un montant en euros a deux décimales au plus.';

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
