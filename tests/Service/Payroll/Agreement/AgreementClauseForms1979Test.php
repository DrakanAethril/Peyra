<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementClauseForms;
use App\Service\Payroll\Agreement\AgreementPending;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forms IDCC 1979 brings (step 9D.1): its delivered file is read whole, each clause typed with what its article says, and
 * a fault in a field of a new form is refused with its path. Texts read on 2026-12-24 in the DILA's open data (KALI): the
 * convention of 30 April 1997, its avenants n° 1 (cadres), 2 (working time), 6 (public holidays), 33 and 36 (grids), 35
 * (apprentices), and the provident scheme of 10 May 2021.
 */
final class AgreementClauseForms1979Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheFileIsReadWhole(): void
    {
        $file = self::agreementFile('1979');

        self::assertSame(['1979', 15, 13], [$file->idcc, \count($file->levels), \count($file->entries)]);
        self::assertSame(['employees', 'supervisors', 'executives'], self::agreement('1979')->getCategoryCodes());
        // Avenant n° 30, art. 2.1: level IV is the agents de maîtrise's, level III still the employees'.
        self::assertSame(['employees', 'supervisors', 'executives'], array_map(static fn (string $level): ?string => self::agreement('1979')->getLevel($level)?->category, ['III-3', 'IV-1', 'V-1']));
        $unverified = array_values(array_filter($file->entries, static fn ($entry): bool => !$entry->entry->verified));
        self::assertSame(['agreement.idcc_1979.meal_benefit'], array_map(static fn ($entry): string => $entry->entry->key, $unverified), 'The contributions on the compensatory indemnity were not read.');
    }

    public function testEveryClauseIsTyped(): void
    {
        $terms = $this->terms('2026-09-30');
        foreach (AgreementClauseType::cases() as $type) {
            self::assertSame(!\in_array($type, [AgreementClauseType::SeniorityBonus, AgreementClauseType::WorkingTimeForfaits, AgreementClauseType::HolidayBonus], true), $terms->has($type), $type->value);
        }

        // Avenant n° 2, art. 3 to 5: 39 hours a week, 169 a month, 17.33 of them overtime.
        $hours = $terms->overtimeBands();
        self::assertNotNull($hours);
        self::assertSame(['39', '169', '17.33', '151.67', 360], [(string) $hours->collectiveWeeklyHours, (string) $hours->monthlyHours?->strippedOfTrailingZeros(), (string) $hours->structuralHours, (string) $hours->legalMonthlyHours(), $hours->annualQuotaHours]);
        self::assertSame(['0.1', '0.2', '0.5'], array_map(static fn (string $path): string => (string) $hours->rateOf($path)?->strippedOfTrailingZeros(), ['from_36', 'from_40', 'from_44']));
        self::assertNull($hours->lastHour(), 'The convention’s own bands never end.');
        self::assertSame(['1.1', '1.2', '1.5'], array_map(static fn (BigDecimal $rest): string => (string) $rest->strippedOfTrailingZeros(), $hours->replacementRest));
        self::assertSame(['17.33', '0', '0'], array_map(static fn (string $contract): string => (string) $hours->structuralHoursOf(BigDecimal::of($contract))->strippedOfTrailingZeros(), ['169', '151.67', '108.33']));

        // Avenant n° 6, art. 6.
        $holidays = $terms->publicHolidays();
        self::assertNull($holidays?->workedPremiumRate);
        self::assertSame(['seniorityMonths' => 12, 'seasonalSeniorityMonths' => 9, 'daysBesidesMayFirst' => 10, 'days' => 6, 'settledWithinMonths' => 6, 'guaranteed' => ['ifWorked' => 'rest_day_or_pay', 'onRestDay' => 'rest_day_or_pay'], 'ordinary' => ['ifWorked' => 'rest_day_or_pay', 'onRestDay' => 'none']], $holidays?->guaranteed);

        // Art. 35: two meals beyond five hours, each worth the minimum garanti.
        $meals = $terms->mealBenefit();
        self::assertSame([true, true, '5', 1, 2], [$meals?->fedOrCompensated, $meals?->indemnitySubject, (string) $meals?->shortDayHours, $meals?->shortDayMeals, $meals?->longDayMeals]);

        // Art. 18.5: 0.86 % of tranche 1 for everybody, half each.
        $provident = $terms->provident();
        self::assertSame(['0.0086', '0.5', '0.015'], array_map(static fn (?BigDecimal $rate): string => (string) $rate?->strippedOfTrailingZeros(), [$provident->allStaff['rate'] ?? null, $provident->allStaff['employerShare'] ?? null, $provident->allStaff['executivesRate'] ?? null]));
        self::assertNull($provident?->percentOf('tranche_1'), 'No contribution of the plan reads it before step 9D.5.');

        // Art. 30, 32 and 33.
        self::assertSame([['fromMonths' => 0, 'months' => null, 'days' => 8], 15], [$terms->notice()?->byCategory['employees']['dismissal'][0], $terms->notice()?->byCategory['employees']['resignation'][1]['days']]);
        self::assertTrue($terms->dismissalIndemnity()?->of('employees')?->legal);
        self::assertSame([true, false, false], array_map(static fn (?string $category): ?bool => $terms->retirementIndemnity()?->appliesTo($category), ['executives', 'employees', null]));

        // Avenant n° 35, art. 2: by age and year, on the level of the year.
        $apprentice = $terms->apprenticePay();
        self::assertSame(['35', '45', '71', '70', '100'], array_map(strval(...), [$apprentice?->percentFor(17, 1, 'employees'), $apprentice?->percentFor(17, 2, 'employees'), $apprentice?->percentFor(20, 3, 'employees'), $apprentice?->percentFor(21, 2, 'employees'), $apprentice?->percentFor(26, 1, 'employees')]));
        self::assertSame(['I-1', 'I-2', 'I-3'], array_map(static fn (int $year): ?string => $apprentice?->levelOf($year), [1, 2, 3]));
    }

    /** The minimum garanti since 1 June 2026 (Cnav, circulaire 2026-16): 4.35, 4.25 before. */
    public function testAMealIsWorthTheMinimumGarantiOfTheDay(): void
    {
        $value = fn (string $day): string => (string) $this->terms($day)->mealBenefit()?->mealValue(self::regulatoryOn($day))?->toDecimal();

        self::assertSame(['4.25', '4.35'], [$value('2026-05-31'), $value('2026-06-01')]);
    }

    /** What the payslip does not calculate yet is a fault of its card; the conventions delivered before have none. */
    public function testWhatIsNotCalculatedYetIsSaid(): void
    {
        self::assertSame(
            ['fault' => true, 'text' => 'Bulletin incomplet : Peyra ne calcule pas encore les heures structurelles et les majorations d’heures, la nourriture, les jours fériés garantis et la prévoyance de branche de la convention (IDCC 1979)'],
            AgreementPending::of($this->terms('2026-09-30')),
        );
        foreach (['3222', '0787', '1486'] as $delivered) {
            self::assertNull(AgreementPending::of(AgreementTerms::at(self::agreement($delivered), self::withAgreement('2026-09-30', $delivered))), $delivered);
        }
    }

    /** @param list<int|string> $path */
    #[DataProvider('faults')]
    public function testAFaultIsRefusedWithItsPath(string $type, array $path, mixed $replacement, string $expected): void
    {
        $value = self::value($type);
        self::assertSame([], self::problems($type, $value), 'The convention’s own value is accepted.');
        $node = &$value;
        foreach ($path as $segment) {
            self::assertIsArray($node);
            $node = &$node[$segment];
        }
        $node = $replacement;
        unset($node);

        self::assertStringContainsString($expected, implode("\n", self::problems($type, $value)));
    }

    /** @return iterable<string, array{string, list<int|string>, mixed, string}> */
    public static function faults(): iterable
    {
        yield 'minimum: a level without a rate' => ['minimum_wage', ['rates'], ['I-1' => '12.00'], 'value.rates : le niveau « I-2 » de la grille n’a pas de minimum'];
        yield 'minimum: a level out of the grid' => ['minimum_wage', ['rates', 'VI-1'], '30.00', 'value.rates.VI-1 : niveau inconnu de la grille'];
        yield 'minimum: three decimals' => ['minimum_wage', ['rates', 'I-1'], '12.005', 'value.rates.I-1 : un montant en euros a deux décimales au plus'];
        yield 'minimum: another element' => ['minimum_wage', ['compared_with'], ['base_salary', 'meals'], 'value.compared_with.1 : forme pas encore construite « meals »'];
        yield 'overtime: a hole between two bands' => ['overtime_bands', ['bands', 1, 'from_hour'], '41', 'value.bands[1].from_hour : 40 attendue'];
        yield 'overtime: hours of the month of another week' => ['overtime_bands', ['monthly_hours'], '173.33', 'value.monthly_hours : 169.00 attendues'];
        yield 'overtime: structural hours of another week' => ['overtime_bands', ['structural_overtime_hours'], '21.67', 'value.structural_overtime_hours : 17.33 attendues'];
        yield 'overtime: structural hours at the law’s premiums' => ['overtime_bands', ['bands'], 'legal', 'value.bands : des heures structurelles demandent les tranches'];
        yield 'overtime: a rest missing' => ['overtime_bands', ['replacement_rest'], ['110', '120'], 'value.replacement_rest : un repos par tranche'];
        yield 'overtime: a rest shorter than the hour' => ['overtime_bands', ['replacement_rest', 0], '90', 'value.replacement_rest.0'];
        yield 'overtime: the quota' => ['overtime_bands', ['annual_quota_hours'], '360.5', 'value.annual_quota_hours : un nombre entier attendu'];
        yield 'holidays: more guaranteed than there are' => ['public_holidays', ['guaranteed_days'], '11', 'value.guaranteed_days : pas plus que les jours fériés'];
        yield 'holidays: an unknown right' => ['public_holidays', ['ordinary', 'on_rest_day'], 'double_pay', 'value.ordinary.on_rest_day : forme pas encore construite « double_pay »'];
        yield 'holidays: seasonal workers' => ['public_holidays', ['seasonal', 'days'], 'all', 'value.seasonal.days : forme pas encore construite « all »'];
        yield 'holidays: no seniority' => ['public_holidays', ['seniority_months'], null, 'value.seniority_months : un nombre entier attendu'];
        yield 'holidays: a minor apprentice' => ['public_holidays', ['apprentice_minor_worked'], 'nothing', 'value.apprentice_minor_worked'];
        yield 'meals: another value' => ['meal_benefit', ['valuation', 'regulatory_key'], 'social.smic_hourly', 'value.valuation.regulatory_key : forme pas encore construite'];
        yield 'meals: no meal' => ['meal_benefit', ['meals_per_day', 0, 'meals'], '0', 'value.meals_per_day.0.meals : un nombre entier positif'];
        yield 'meals: a hole between the two days' => ['meal_benefit', ['meals_per_day', 1, 'above_daily_hours'], '6', 'value.meals_per_day.1.above_daily_hours : la seconde journée commence'];
        yield 'meals: the indemnity' => ['meal_benefit', ['compensatory_indemnity', 'subject_to_contributions'], 'yes', 'value.compensatory_indemnity.subject_to_contributions : true ou false'];
        yield 'apprentices: a level out of the grid' => ['apprentice_pay', ['levels', 2], 'I-4', 'value.levels.2 : niveau inconnu de la grille'];
        yield 'apprentices: two levels' => ['apprentice_pay', ['levels'], ['I-1', 'I-2'], 'value.levels : trois niveaux'];
        yield 'apprentices: two years' => ['apprentice_pay', ['from_26'], ['100', '100'], 'value.from_26 : trois taux'];
        yield 'provident: no scheme' => ['provident', ['branch_regime'], false, 'value.branch_regime : des taux de branche demandent true'];
        yield 'provident: another base' => ['provident', ['all_staff', 'base'], 'tranche_2', 'value.all_staff.base : forme pas encore construite « tranche_2 »'];
        yield 'provident: the employer’s share' => ['provident', ['all_staff', 'employer_percent'], '150', 'value.all_staff.employer_percent'];
        yield 'notice: half a day' => ['notice', ['employees', 'dismissal', 0, 'days'], '7.5', 'value.employees.dismissal.0.days : un nombre entier attendu'];
        yield 'notice: days and months' => ['notice', ['employees', 'dismissal', 0, 'months'], '1', 'value.employees.dismissal.0.months : champ inconnu'];
        yield 'trial: a level out of the grid' => ['trial_period', ['employees', 'not_renewable_levels'], ['I-9'], 'value.employees.not_renewable_levels.0'];
        yield 'dismissal: another form' => ['dismissal_indemnity', ['all_categories', 'form'], 'none', 'value.all_categories.form : forme pas encore construite « none »'];
        yield 'dismissal: bands beside the law’s' => ['dismissal_indemnity', ['all_categories', 'seniority_months'], '24', 'value.all_categories.seniority_months : champ inconnu'];
        yield 'retirement: an unknown category' => ['retirement_indemnity', ['categories'], ['cooks'], 'value.categories.0'];
    }

    private function terms(string $day): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('1979'), self::withAgreement($day, '1979'));
    }

    /** @return array<array-key, mixed> the last value of the file */
    private static function value(string $type): array
    {
        $value = null;
        foreach (self::agreementFile('1979')->entries as $entry) {
            $value = $entry->clause->value === $type ? $entry->entry->tree : $value;
        }
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<string>
     */
    private static function problems(string $type, array $value): array
    {
        $agreement = self::agreement('1979');

        return AgreementClauseForms::problems(AgreementClauseType::from($type), $value, $agreement->getCategoryCodes(), $agreement->getLevelCodes());
    }
}
