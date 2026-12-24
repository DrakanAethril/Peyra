<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementClauseForms;
use App\Service\Regulatory\RegulatoryTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The forms of the eleven clause types of IDCC 3222 (lot 9, step 9A.1): each type's value as the
 * convention's file writes it is accepted, and a fault in each of its fields is refused with the
 * field's path. The values are the file's (config/regulatory/conventions/idcc-3222.yaml), on a
 * shortened grid. The forms 787 brings: AgreementClauseForms0787Test.
 */
final class AgreementClauseFormsTest extends TestCase
{
    private const array CATEGORIES = ['workers', 'supervisors', 'executives'];

    private const array LEVELS = ['N1', 'N2E2', 'TAM-N5E3', 'C-N8E1'];

    private const array VALID = [
        'minimum_wage' => '{form: monthly_amount, reference_hours: 151.67, compared_with: [base_salary], amounts: {N1: 1868, N2E2: 1872, TAM-N5E3: 2112, C-N8E1: 3326}}',
        'seniority_bonus' => '{form: grid_by_level, thresholds_years: [3, 6, 9, 12, 15], reference_hours: 151.67, part_time: prorata_hours, mode: minimum, amounts: {N1: [36.44, 72.89, 109.33, 145.79, 182.23], TAM-N5E3: [51.17, 102.34, 153.51, 204.69, 255.87]}}',
        'holiday_bonus' => '{form: percent_of_leave_pay, rate: 20.00, paid_with: leave_taken}',
        'overtime_bands' => '{collective_weekly_hours: 35, bands: legal, minimum_rate: 25.00}',
        'public_holidays' => '{worked_premium_rate: 100.00, applies_to: [holiday_on_working_day_exceptional, holiday_on_rest_day], cumulative_with_overtime: false}',
        'sick_pay' => <<<'YAML'
            seniority_months: 12
            base: gross
            deduct: [ijss, provident]
            rolling_months: 12
            by_category:
              workers:
                carence_days: 3
                bands:
                  - {from_years: 1, to_years: 5, periods: [{days: 45, rate: 100.00}, {days: 45, rate: 75.00}]}
                  - {from_years: 5, to_years: null, periods: [{days: 90, rate: 100.00}, {days: 60, rate: 75.00}]}
                cap_days_12_months: 150
              executives:
                carence_days: 0
                bands:
                  - {from_years: 1, to_years: 5, periods: [{days: 90, rate: 100.00}, {days: 90, rate: 50.00}]}
                  - {from_years: 5, to_years: null, periods: [{days: 120, rate: 100.00}, {days: 120, rate: 50.00}]}
                cap_days_12_months: 150
            YAML,
        'provident' => '{branch_regime: false, company_contract: required}',
        'trial_period' => '{workers: {months: 2, renewal_months: 1}, supervisors: {months: 3, renewal_months: 2}, executives: {months: 4, renewal_months: 4}}',
        'notice' => <<<'YAML'
            workers: {dismissal: [{from_months: 0, months: 2}], resignation: [{from_months: 0, months: 1}]}
            supervisors: {dismissal: [{from_months: 0, months: 2}], resignation: [{from_months: 0, months: 2}]}
            executives: {dismissal: [{from_months: 0, months: 3}], resignation: [{from_months: 0, months: 3}]}
            rule: longest_with_legal
            YAML,
        'dismissal_indemnity' => <<<'YAML'
            all_categories:
              seniority_months: 8
              bands: [{from_years: 0, to_years: 10, months_per_year: 0.2}, {from_years: 10, to_years: 20, months_per_year: 0.333333}, {from_years: 20, to_years: null, months_per_year: 0.5}]
              cap_months: 12
              reference: best_of_12_or_3
            rule: highest_with_legal
            YAML,
        'retirement_indemnity' => <<<'YAML'
            departure: {form: thresholds, seniority_years_min: 10, thresholds: [{years: 10, months: 1.0}, {years: 15, months: 1.5}, {years: 20, months: 2.5}, {years: 30, months: 4.0}]}
            mandatory: {form: legal_dismissal}
            rule: highest_with_legal
            YAML,
    ];

    public function testTheElevenTypesOf3222AndNoOther(): void
    {
        // That every built type is one of 3222's: AgreementFileTest reads them all in its file.
        $built = array_column(AgreementClauseType::cases(), 'value');
        foreach (['paid_break', 'annual_bonus'] as $later) {
            self::assertNotContains($later, $built, 'A type enters with the first convention that uses it (2216).');
        }
        foreach (AgreementClauseType::cases() as $type) {
            self::assertNotSame('', $type->label());
        }
    }

    #[DataProvider('types')]
    public function testTheConventionsValueIsAccepted(string $type): void
    {
        self::assertSame([], self::problems($type, self::value($type)));
    }

    /** @return iterable<string, array{string}> */
    public static function types(): iterable
    {
        foreach (array_keys(self::VALID) as $type) {
            yield $type => [$type];
        }
    }

    /**
     * @param list<int|string> $path
     */
    #[DataProvider('faults')]
    public function testAFaultInAFieldIsRefusedWithItsPath(string $type, array $path, mixed $replacement, string $expected): void
    {
        $value = self::value($type);
        $mutated = self::replace($value, $path, $replacement);

        $problems = self::problems($type, $mutated);

        self::assertNotSame([], $problems, 'The fault is seen.');
        self::assertStringContainsString($expected, implode("\n", $problems));
    }

    /** @return iterable<string, array{string, list<int|string>, mixed, string}> */
    public static function faults(): iterable
    {
        $absent = new \stdClass();

        // minimum_wage
        yield 'minimum: a form nobody builds' => ['minimum_wage', ['form'], 'daily_rate', 'forme pas encore construite « daily_rate »'];
        yield 'minimum: amounts under the hourly form' => ['minimum_wage', ['form'], 'hourly_rate', 'value.amounts : champ inconnu'];
        yield 'minimum: reference hours' => ['minimum_wage', ['reference_hours'], 'cent', 'value.reference_hours : un nombre attendu'];
        yield 'minimum: zero hours' => ['minimum_wage', ['reference_hours'], '0', 'value.reference_hours : un nombre positif'];
        yield 'minimum: compared with the paid break, a form of 2216' => ['minimum_wage', ['compared_with', 1], 'paid_break', 'value.compared_with.1 : forme pas encore construite « paid_break »'];
        yield 'minimum: unknown level' => ['minimum_wage', ['amounts', 'N9'], '1900', 'value.amounts.N9 : niveau inconnu de la grille'];
        yield 'minimum: level without minimum' => ['minimum_wage', ['amounts', 'N1'], $absent, 'value.amounts : le niveau « N1 » de la grille n’a pas de minimum'];
        yield 'minimum: three decimals' => ['minimum_wage', ['amounts', 'N1'], '1868.001', 'value.amounts.N1 : un montant en euros a deux décimales au plus'];
        yield 'minimum: negative' => ['minimum_wage', ['amounts', 'N1'], '-1868', 'value.amounts.N1 : un nombre positif'];
        yield 'minimum: missing field' => ['minimum_wage', ['amounts'], $absent, 'value.amounts : champ obligatoire'];
        yield 'minimum: unknown field' => ['minimum_wage', ['monthly_guaranteed'], '1900', 'value.monthly_guaranteed : champ inconnu'];

        // seniority_bonus
        yield 'seniority: entitlement mode' => ['seniority_bonus', ['mode'], 'entitlement', 'value.mode : forme pas encore construite « entitlement »'];
        yield 'seniority: part time' => ['seniority_bonus', ['part_time'], 'full', 'value.part_time : forme pas encore construite « full »'];
        yield 'seniority: thresholds not increasing' => ['seniority_bonus', ['thresholds_years', 2], '5', 'value.thresholds_years.2 : les seuils sont croissants'];
        yield 'seniority: threshold not an integer' => ['seniority_bonus', ['thresholds_years', 0], '2.5', 'value.thresholds_years.0 : un nombre entier attendu'];
        yield 'seniority: one amount per threshold' => ['seniority_bonus', ['amounts', 'N1', 4], $absent, 'value.amounts.N1 : un montant par seuil d’ancienneté (5 attendus)'];
        yield 'seniority: unknown level' => ['seniority_bonus', ['amounts', 'N7'], ['1', '2', '3', '4', '5'], 'value.amounts.N7 : niveau inconnu de la grille'];
        yield 'seniority: an amount going down' => ['seniority_bonus', ['amounts', 'N1', 3], '100', 'value.amounts.N1.3 : un montant ne baisse pas'];
        yield 'seniority: reference hours' => ['seniority_bonus', ['reference_hours'], true, 'value.reference_hours : un nombre attendu'];

        // holiday_bonus
        yield 'holiday: paid with' => ['holiday_bonus', ['paid_with'], 'in_june', 'value.paid_with : forme pas encore construite « in_june »'];
        yield 'holiday: form' => ['holiday_bonus', ['form'], 'flat_amount', 'value.form : forme pas encore construite « flat_amount »'];
        yield 'holiday: rate above 100' => ['holiday_bonus', ['rate'], '120', 'value.rate : un taux en pourcentage, 100 au plus'];
        yield 'holiday: rate zero' => ['holiday_bonus', ['rate'], '0', 'value.rate : un nombre positif'];

        // overtime_bands
        yield 'overtime: the bands start at the 36th hour' => ['overtime_bands', ['bands'], [['from_hour' => '37', 'to_hour' => '39', 'rate' => '10']], 'value.bands[0].from_hour : 36 attendue'];
        yield 'overtime: the bands follow each other' => ['overtime_bands', ['bands'], [['from_hour' => '36', 'to_hour' => '39', 'rate' => '10'], ['from_hour' => '41', 'to_hour' => null, 'rate' => '20']], 'value.bands[1].from_hour : 40 attendue'];
        yield 'overtime: nothing after an open band' => ['overtime_bands', ['bands'], [['from_hour' => '36', 'to_hour' => null, 'rate' => '10'], ['from_hour' => '40', 'to_hour' => null, 'rate' => '20']], 'value.bands[1].from_hour : la tranche précédente est sans fin'];
        yield 'overtime: a band ends after it starts' => ['overtime_bands', ['bands'], [['from_hour' => '36', 'to_hour' => '35', 'rate' => '10']], 'value.bands[0].to_hour : la dernière heure suit la première'];
        yield 'overtime: no band' => ['overtime_bands', ['bands'], [], 'value.bands : une liste non vide'];
        yield 'overtime: payment' => ['overtime_bands', ['payment'], 'rest', 'value.payment : forme pas encore construite « rest »'];
        yield 'overtime: unknown word' => ['overtime_bands', ['bands'], 'hcr', 'value.bands : forme pas encore construite « hcr »'];
        yield 'overtime: structural hours without the month’s' => ['overtime_bands', ['structural_overtime_hours'], '17.33', 'vont ensemble'];
        yield 'overtime: weekly hours' => ['overtime_bands', ['collective_weekly_hours'], 'trente-cinq', 'value.collective_weekly_hours : un nombre attendu'];
        yield 'overtime: minimum rate' => ['overtime_bands', ['minimum_rate'], '250', 'value.minimum_rate : un taux en pourcentage'];

        // public_holidays
        yield 'holidays: premium' => ['public_holidays', ['worked_premium_rate'], 'double', 'value.worked_premium_rate : un nombre attendu'];
        yield 'holidays: applies to' => ['public_holidays', ['applies_to', 0], 'sunday', 'value.applies_to.0 : forme pas encore construite « sunday »'];
        yield 'holidays: twice the same' => ['public_holidays', ['applies_to', 1], 'holiday_on_working_day_exceptional', 'value.applies_to : un élément n’y figure qu’une fois'];
        yield 'holidays: cumulative' => ['public_holidays', ['cumulative_with_overtime'], 'non', 'value.cumulative_with_overtime : true ou false'];
        yield 'holidays: a premium beside guaranteed days' => ['public_holidays', ['guaranteed_days'], '6', 'value.worked_premium_rate : champ inconnu'];

        // sick_pay
        yield 'sick: an unknown base' => ['sick_pay', ['base'], 'base_salary', 'value.base : forme pas encore construite « base_salary »'];
        yield 'sick: an unknown window' => ['sick_pay', ['rolling_months'], 'leave_year', 'value.rolling_months : forme pas encore construite « leave_year »'];
        yield 'sick: deduct' => ['sick_pay', ['deduct', 1], 'mutual', 'value.deduct.1 : forme pas encore construite « mutual »'];
        yield 'sick: seniority months' => ['sick_pay', ['seniority_months'], '-1', 'value.seniority_months : un nombre entier attendu'];
        yield 'sick: unknown category' => ['sick_pay', ['by_category', 'apprentices'], ['carence_days' => '0'], 'value.by_category.apprentices : catégorie inconnue de la convention'];
        yield 'sick: carence lifted, a form of 2216' => ['sick_pay', ['by_category', 'workers', 'no_carence_when'], ['hospitalisation'], 'value.by_category.workers.no_carence_when : champ inconnu'];
        yield 'sick: carence counted in an unknown way' => ['sick_pay', ['by_category', 'workers', 'carence_counted_in'], 'hours', 'value.by_category.workers.carence_counted_in : forme pas encore construite « hours »'];
        yield 'sick: carence days' => ['sick_pay', ['by_category', 'workers', 'carence_days'], 'trois', 'value.by_category.workers.carence_days : un nombre entier attendu'];
        yield 'sick: cap' => ['sick_pay', ['by_category', 'workers', 'cap_days_12_months'], '0', 'value.by_category.workers.cap_days_12_months : un nombre entier positif'];
        yield 'sick: bands not contiguous' => ['sick_pay', ['by_category', 'workers', 'bands', 1, 'from_years'], '6', 'value.by_category.workers.bands.1.from_years : une tranche commence où finit la précédente'];
        yield 'sick: band ending before it starts' => ['sick_pay', ['by_category', 'workers', 'bands', 0, 'to_years'], '1', 'value.by_category.workers.bands.0.to_years : une tranche finit après son début'];
        yield 'sick: last band closed' => ['sick_pay', ['by_category', 'workers', 'bands', 1, 'to_years'], '30', 'value.by_category.workers.bands.1.to_years : la dernière tranche est ouverte'];
        yield 'sick: period days' => ['sick_pay', ['by_category', 'workers', 'bands', 0, 'periods', 0, 'days'], '0', 'value.by_category.workers.bands.0.periods.0.days : un nombre entier positif'];
        yield 'sick: period rate' => ['sick_pay', ['by_category', 'workers', 'bands', 0, 'periods', 1, 'rate'], '175', 'value.by_category.workers.bands.0.periods.1.rate : un taux en pourcentage'];
        yield 'sick: no periods' => ['sick_pay', ['by_category', 'workers', 'bands', 0, 'periods'], [], 'value.by_category.workers.bands.0.periods : une liste non vide'];

        // provident
        yield 'provident: a branch scheme, a form of Syntec' => ['provident', ['branch_regime'], true, 'value.branch_regime : forme pas encore construite'];
        yield 'provident: branch regime' => ['provident', ['branch_regime'], 'non', 'value.branch_regime : true ou false'];
        yield 'provident: contract' => ['provident', ['company_contract'], 'optional', 'value.company_contract : forme pas encore construite « optional »'];
        yield 'provident: rates without a branch scheme' => ['provident', ['rates'], ['t1' => '1.5'], 'value.company_contract : champ inconnu'];

        // trial_period
        yield 'trial: up to a coefficient' => ['trial_period', ['workers', 'until_coefficient'], '0', 'value.workers.until_coefficient : un nombre entier positif'];
        yield 'trial: unknown category' => ['trial_period', ['apprentices'], ['months' => '1', 'renewal_months' => '0'], 'value.apprentices : catégorie inconnue de la convention'];
        yield 'trial: a category missing' => ['trial_period', ['executives'], $absent, 'value : la catégorie « executives » manque'];
        yield 'trial: months' => ['trial_period', ['workers', 'months'], '0', 'value.workers.months : un nombre entier positif'];
        yield 'trial: renewal' => ['trial_period', ['supervisors', 'renewal_months'], 'deux', 'value.supervisors.renewal_months : un nombre entier attendu'];

        // notice
        yield 'notice: rule' => ['notice', ['rule'], 'conventional_only', 'value.rule : forme pas encore construite « conventional_only »'];
        yield 'notice: rule missing' => ['notice', ['rule'], $absent, 'value.rule : champ obligatoire'];
        yield 'notice: a category missing' => ['notice', ['supervisors'], $absent, 'value : la catégorie « supervisors » manque'];
        yield 'notice: first step after 0' => ['notice', ['workers', 'dismissal', 0, 'from_months'], '6', 'value.workers.dismissal.0.from_months : la première durée vaut dès 0 mois'];
        yield 'notice: steps not increasing' => ['notice', ['workers', 'dismissal', 1], ['from_months' => '0', 'months' => '3'], 'value.workers.dismissal.1.from_months : les seuils d’ancienneté sont croissants'];
        yield 'notice: months' => ['notice', ['executives', 'resignation', 0, 'months'], 'trois', 'value.executives.resignation.0.months : un nombre attendu'];
        yield 'notice: days and months together' => ['notice', ['workers', 'dismissal', 0, 'days'], '8', 'value.workers.dismissal.0.months : champ inconnu'];
        yield 'notice: unknown ground' => ['notice', ['workers', 'transfer'], [['from_months' => '0', 'months' => '1']], 'value.workers.transfer : champ inconnu'];

        // dismissal_indemnity
        yield 'dismissal: the legal form outside the categories' => ['dismissal_indemnity', ['form'], 'legal', 'value.form : forme pas encore construite « legal »'];
        yield 'dismissal: by category, a form of Syntec' => ['dismissal_indemnity', ['by_category'], ['executives' => []], 'value.by_category : champ inconnu'];
        yield 'dismissal: rule' => ['dismissal_indemnity', ['rule'], 'conventional', 'value.rule : forme pas encore construite « conventional »'];
        yield 'dismissal: reference' => ['dismissal_indemnity', ['all_categories', 'reference'], 'last_month', 'value.all_categories.reference : forme pas encore construite « last_month »'];
        yield 'dismissal: first band after 0' => ['dismissal_indemnity', ['all_categories', 'bands', 0, 'from_years'], '1', 'value.all_categories.bands.0.from_years : la première tranche commence à 0 an'];
        yield 'dismissal: months per year' => ['dismissal_indemnity', ['all_categories', 'bands', 1, 'months_per_year'], '0', 'value.all_categories.bands.1.months_per_year : un nombre positif'];
        yield 'dismissal: an open band in the middle' => ['dismissal_indemnity', ['all_categories', 'bands', 0, 'to_years'], null, 'value.all_categories.bands.0.to_years : seule la dernière tranche est ouverte'];
        yield 'dismissal: cap' => ['dismissal_indemnity', ['all_categories', 'cap_months'], 'douze', 'value.all_categories.cap_months : un nombre attendu'];
        yield 'dismissal: seniority' => ['dismissal_indemnity', ['all_categories', 'seniority_months'], '8.5', 'value.all_categories.seniority_months : un nombre entier attendu'];

        // retirement_indemnity
        yield 'retirement: mandatory' => ['retirement_indemnity', ['mandatory', 'form'], 'thresholds', 'value.mandatory.form : forme pas encore construite « thresholds »'];
        yield 'retirement: rule' => ['retirement_indemnity', ['rule'], 'legal_only', 'value.rule : forme pas encore construite « legal_only »'];
        yield 'retirement: thresholds not increasing' => ['retirement_indemnity', ['departure', 'thresholds', 2, 'years'], '15', 'value.departure.thresholds.2.years : les seuils sont croissants'];
        yield 'retirement: months going down' => ['retirement_indemnity', ['departure', 'thresholds', 3, 'months'], '2', 'value.departure.thresholds.3.months : l’indemnité ne baisse pas'];
        yield 'retirement: seniority' => ['retirement_indemnity', ['departure', 'seniority_years_min'], 'dix', 'value.departure.seniority_years_min : un nombre entier attendu'];
    }

    /** A value that is not a map at all is named as such. */
    public function testAValueThatIsNotAStructureIsRefused(): void
    {
        foreach (AgreementClauseType::cases() as $type) {
            self::assertNotSame([], AgreementClauseForms::problems($type, '20', self::CATEGORIES, self::LEVELS), $type->value);
        }
    }

    /** @return array<array-key, mixed> */
    private static function value(string $type): array
    {
        $tree = RegulatoryTree::fromYaml(Yaml::parse(self::VALID[$type]));
        self::assertIsArray($tree);

        return $tree;
    }

    /**
     * The value with the node at $path replaced (an stdClass removes it).
     *
     * @param array<array-key, mixed> $value
     * @param list<int|string>        $path
     *
     * @return array<array-key, mixed>
     */
    private static function replace(array $value, array $path, mixed $replacement): array
    {
        $segment = array_shift($path);
        self::assertNotNull($segment);
        if ([] === $path) {
            if ($replacement instanceof \stdClass) {
                $wasList = array_is_list($value);
                unset($value[$segment]);
                if ($wasList) {
                    $value = array_values($value);
                }
            } else {
                $value[$segment] = $replacement;
            }

            return $value;
        }
        $child = $value[$segment] ?? null;
        self::assertIsArray($child, 'The path leads to a structure.');
        $value[$segment] = self::replace($child, $path, $replacement);

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return list<string>
     */
    private static function problems(string $type, array $value): array
    {
        return AgreementClauseForms::problems(AgreementClauseType::from($type), $value, self::CATEGORIES, self::LEVELS);
    }
}
