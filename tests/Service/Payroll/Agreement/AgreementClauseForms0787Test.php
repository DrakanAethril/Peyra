<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementClauseForms;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forms IDCC 787 brings to the clause types of 3222 (step 9B.2): its delivered file is read whole, each clause typed
 * with what its article says, and a fault in a field of a new form is refused with its path. Texts read on 2026-12-22:
 * the convention's articles (Légifrance's edition of 30/01/2019), accords n° 47 (05/10/2023) and n° 48 (05/12/2025).
 */
final class AgreementClauseForms0787Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheFileIsReadWhole(): void
    {
        $file = self::agreementFile('0787');

        self::assertSame('0787', $file->idcc);
        self::assertTrue($file->scopeVerified, 'Art. 1.1 read.');
        self::assertCount(13, $file->levels);
        self::assertSame(['employees', 'executives', 'members'], self::agreement('0787')->getCategoryCodes());
        self::assertSame(['IDX40'], self::agreement('0787')->getLevelCodesWithoutCoefficient());
        self::assertSame('executives', self::agreement('0787')->getLevel('330')?->category);
        self::assertCount(10, $file->entries);
        $unverified = array_values(array_filter($file->entries, static fn ($entry): bool => !$entry->entry->verified));
        self::assertSame(['agreement.idcc_0787.overtime_bands'], array_map(static fn ($entry): string => $entry->entry->key, $unverified), 'The 10 % of art. 8.2.3.2, read in a copy of 2019: the version in force is to read.');
    }

    public function testEveryClauseIsTyped(): void
    {
        $terms = AgreementTerms::at(self::agreement('0787'), self::withAgreement('2026-03-31', '0787'));

        // Art. 5.1.2: 3, 6, 9, 12, 15 times the base point a year; not reduced by an absence paid, nor by six working days unpaid.
        $seniority = $terms->seniorityBonus();
        self::assertSame(['point_multiple', 'entitlement', [3, 6, 9, 12, 15], [3, 6, 9, 12, 15]], [$seniority?->form, $seniority?->mode, $seniority?->thresholdsYears, $seniority?->multiples]);
        self::assertSame(['maintained_absence', 'unpaid_absence_up_to_6_working_days'], $seniority?->keptDuring);

        // Art. 7.3: one year, from the 4th calendar day, 30 days an arrest waiting days included, 30 days a calendar year, up to the net.
        $sick = $terms->sickPay();
        self::assertNotNull($sick);
        self::assertSame(['net_guarantee', null, 31, 12], [$sick->base, $sick->rollingMonths, $sick->providentTakesOverOnDay, $sick->seniorityMonths]);
        foreach (['employees', 'executives', 'members'] as $category) {
            $rules = $sick->termsOf($category);
            self::assertSame([3, false, true, 30], [$rules['carenceDays'] ?? null, $rules['carenceWorkedDays'] ?? null, $rules['carenceIncluded'] ?? null, $rules['capDays12Months'] ?? null]);
        }
        self::assertSame(30, $sick->periodsFor('employees', 12)[0]['days']);
        self::assertSame([], $sick->periodsFor('employees', 11));
        self::assertNull($sick->termsOf(null));

        // Art. 7.4 and 7.4.2.
        $provident = $terms->provident();
        self::assertFalse($provident?->branchRegime);
        $imposed = $provident->imposed;
        self::assertNotNull($imposed);
        self::assertSame(['0.5', '0.015', '0.8'], array_map(static fn (BigDecimal $rate): string => (string) $rate->strippedOfTrailingZeros(), [$imposed['employeeShare'], $imposed['executivesRate'], $imposed['incapacityRate']]));
        self::assertSame([12, 6, 1, 31], [$imposed['seniorityMonths'], $imposed['deathCapitalMonths'], $imposed['deathPerChildMonths'], $imposed['incapacityFromDay']]);

        // Art. 6.2.1: 2/10, then 2/10 + 2/15 = 1/3, no cap, on the law's reference salary.
        $dismissal = $terms->dismissalIndemnity();
        self::assertSame(['1/5', '1/3'], array_map(static fn (array $band): string => (string) $band['monthsPerYear'], $dismissal->bands ?? []));
        self::assertNull($dismissal?->capMonths);
        self::assertSame('legal', $dismissal?->reference);

        // Art. 6.2.4.1: half a month from 5 years, 1/10 for each complete year beyond.
        $retirement = $terms->retirementIndemnity();
        self::assertSame(['1/2', '1/10', 6, 5, []], [(string) $retirement?->departureBaseMonths, (string) $retirement?->departurePerYearMonths, $retirement?->departurePerYearFrom, $retirement?->departureSeniorityYearsMin, $retirement?->departureThresholds]);

        // Art. 8.2.3.2: 10 % from the 36th to the 39th hour, a rest unless the employee agreed in writing to be paid.
        $overtime = $terms->overtimeBands();
        self::assertSame(['conventional', null, ['from_36'], 39, true], [$overtime?->bands, $overtime?->minimumRate, array_keys($overtime->own ?? []), $overtime?->lastHour(), $overtime?->paidOnWrittenAgreement]);
        self::assertSame('0.1', (string) $overtime?->rateOf('from_36')?->strippedOfTrailingZeros());
        self::assertSame(['months' => 2, 'renewalMonths' => 2, 'untilCoefficient' => 329], $terms->trialPeriod()?->byCategory['employees']);
        self::assertSame('2', (string) $terms->notice()?->byCategory['employees']['dismissal'][1]['months']);
    }

    /** @param list<string> $path */
    #[DataProvider('faults')]
    public function testAFaultInAFieldIsRefusedWithItsPath(AgreementClauseType $type, array $path, mixed $replacement, string $expected): void
    {
        $agreement = self::agreement('0787');
        $tree = null;
        foreach (self::agreementFile('0787')->entries as $entry) {
            if ($entry->clause === $type) {
                $tree = $entry->entry->tree;
            }
        }
        self::assertIsArray($tree);
        $problems = static fn (array $value): array => AgreementClauseForms::problems($type, $value, $agreement->getCategoryCodes(), $agreement->getLevelCodes(), $agreement->getLevelCodesWithoutCoefficient());
        self::assertSame([], $problems($tree));

        self::assertStringContainsString($expected, implode("\n", $problems(array_replace_recursive($tree, self::at($path, $replacement)))));
    }

    /** @return iterable<string, array{AgreementClauseType, list<string>, mixed, string}> */
    public static function faults(): iterable
    {
        yield 'base points' => [AgreementClauseType::MinimumWage, ['base_points'], '164.5', 'value.base_points : un nombre entier attendu'];
        yield 'base value' => [AgreementClauseType::MinimumWage, ['base_value'], '131.543', 'value.base_value : un montant en euros a deux décimales au plus'];
        yield 'hierarchical value' => [AgreementClauseType::MinimumWage, ['hierarchical_value'], '0', 'value.hierarchical_value : un nombre positif'];
        yield 'monthly check' => [AgreementClauseType::MinimumWage, ['monthly_check'], 'none', 'value.monthly_check : forme pas encore construite « none »'];
        yield 'a minimum of its own for a coefficient' => [AgreementClauseType::MinimumWage, ['member_annual_minimum', '450'], '50000', 'value.member_annual_minimum.450 : ce niveau a un coefficient'];
        yield 'an unknown level' => [AgreementClauseType::MinimumWage, ['member_annual_minimum', 'IDX50'], '50000', 'value.member_annual_minimum.IDX50 : niveau inconnu de la grille'];
        yield 'an unknown point' => [AgreementClauseType::SeniorityBonus, ['point'], 'hierarchical_value', 'value.point : forme pas encore construite'];
        yield 'the other mode' => [AgreementClauseType::SeniorityBonus, ['mode'], 'minimum', 'value.mode : forme pas encore construite « minimum »'];
        yield 'one multiple per threshold' => [AgreementClauseType::SeniorityBonus, ['multiples'], [5 => '18'], 'value.multiples : un multiple par seuil d’ancienneté (5 attendus)'];
        yield 'kept during' => [AgreementClauseType::SeniorityBonus, ['kept_during'], ['strike'], 'value.kept_during.0 : forme pas encore construite « strike »'];
        yield 'waiting days counted in the period' => [AgreementClauseType::SickPay, ['by_category', 'all', 'carence_included'], 'oui', 'value.by_category.all.carence_included : true ou false'];
        yield 'everybody and a category' => [AgreementClauseType::SickPay, ['by_category', 'members'], [], 'value.by_category.all : catégorie inconnue'];
        yield 'a share of the net' => [AgreementClauseType::SickPay, ['by_category', 'all', 'bands', '0', 'periods', '0', 'rate'], '90', 'value.by_category.all.bands.0.periods : une garantie du net a une seule période, à 100'];
        yield 'provident day' => [AgreementClauseType::SickPay, ['provident_takes_over_on_day'], '0', 'value.provident_takes_over_on_day : un nombre entier positif'];
        yield 'executives extra' => [AgreementClauseType::Provident, ['executives_extra', 'base'], 'gross', 'value.executives_extra.base : forme pas encore construite « gross »'];
        yield 'a guarantee' => [AgreementClauseType::Provident, ['guarantees', 'incapacity_rate_gross'], '800', 'value.guarantees.incapacity_rate_gross : un taux en pourcentage'];
        yield 'a branch scheme' => [AgreementClauseType::Provident, ['branch_regime'], true, 'value.branch_regime : forme pas encore construite'];
        yield 'a year counted twice' => [AgreementClauseType::RetirementIndemnity, ['departure', 'per_year_from'], '5', 'value.departure.per_year_from : une année ne compte en plus'];
        yield 'months a year' => [AgreementClauseType::RetirementIndemnity, ['departure', 'per_year_months'], '0', 'value.departure.per_year_months : un nombre positif'];
    }

    public function testALevelWithoutCoefficientNeedsItsMinimum(): void
    {
        $agreement = self::agreement('0787');
        $value = ['form' => 'annual_points', 'base_points' => '164', 'base_value' => '131.54', 'hierarchical_value' => '79.85', 'reference_hours' => '151.67', 'compared_with' => ['base_salary'], 'monthly_check' => 'annual_divided_by_12'];

        self::assertSame(['value.member_annual_minimum : le niveau « IDX40 », sans coefficient, n’a pas de minimum.'], AgreementClauseForms::problems(AgreementClauseType::MinimumWage, $value, $agreement->getCategoryCodes(), $agreement->getLevelCodes(), $agreement->getLevelCodesWithoutCoefficient()));
    }

    /**
     * @param list<string> $path
     *
     * @return array<string, mixed>
     */
    private static function at(array $path, mixed $value): array
    {
        $segment = array_shift($path) ?? throw new \LogicException('A path has a segment.');

        return [$segment => [] === $path ? $value : self::at($path, $value)];
    }
}
