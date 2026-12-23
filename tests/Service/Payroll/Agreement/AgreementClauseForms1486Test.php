<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementClauseForms;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forms IDCC 1486 brings (step 9C.1): its delivered file is read whole, each clause typed with what its article says,
 * and a fault in a field of a new form is refused with its path. Texts read on 2026-12-23: the convention in its
 * consolidated version, the agreement of 22 June 1999 on the working time and its avenant n° 2 of 13 December 2022, the
 * grid of 26 June 2024, the provident agreement of 27 March 1997 and its avenant n° 8.
 */
final class AgreementClauseForms1486Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheFileIsReadWhole(): void
    {
        $file = self::agreementFile('1486');

        self::assertSame(['1486', 17, 14], [$file->idcc, \count($file->levels), \count($file->entries)]);
        self::assertSame(['etam', 'executives'], self::agreement('1486')->getCategoryCodes());
        self::assertSame([115, 'executives'], [self::agreement('1486')->getLevel('IC2.1-115')?->coefficient, self::agreement('1486')->getLevel('IC2.1-115')?->category]);
        $unverified = array_values(array_filter($file->entries, static fn ($entry): bool => !$entry->entry->verified));
        self::assertSame(['agreement.idcc_1486.working_time_forfaits', 'agreement.idcc_1486.health'], array_map(static fn ($entry): string => $entry->entry->key, $unverified), 'The wording before July 2024, and the health scheme.');
    }

    public function testEveryClauseIsTyped(): void
    {
        $terms = AgreementTerms::at(self::agreement('1486'), self::withAgreement('2026-09-30', '1486'));
        foreach (AgreementClauseType::cases() as $type) {
            self::assertSame(AgreementClauseType::SeniorityBonus !== $type, $terms->has($type), $type->value.': every type but a seniority bonus.');
        }

        // Accord of 22 June 1999, art. 2 to 4.
        $forfaits = $terms->workingTimeForfaits();
        self::assertSame(['modalite_1', 'modalite_2', 'modalite_3'], array_keys($forfaits->modalities ?? []));
        $missions = $forfaits?->modality('modalite_2');
        $autonomy = $forfaits?->modality('modalite_3');
        self::assertNotNull($missions);
        self::assertNotNull($autonomy);
        self::assertSame([false, 219, ['executives'], 'monthly_ceiling', null], [$missions->isInDays(), $missions->maxDays, $missions->categories, $missions->minSalary, $missions->minLevel]);
        self::assertSame([true, 218, 'IC2.3', 'twice_annual_ceiling'], [$autonomy->isInDays(), $autonomy->maxDays, $autonomy->minLevel, $autonomy->orSalaryAbove]);
        self::assertSame(['115', '122', '120', null], [(string) $missions->percentFor('IC2.2'), (string) $autonomy->percentFor('IC2.3'), (string) $autonomy->percentFor('IC3.1'), $forfaits?->modality('modalite_1')?->percentFor('E1.1')]);

        // Art. 7.3, 6.3, 9.2.
        self::assertSame(['0.1', 'all_leave_pay'], [(string) $terms->holidayBonus()?->rate->strippedOfTrailingZeros(), $terms->holidayBonus()?->paidWith]);
        self::assertTrue($terms->publicHolidays()?->cumulativeWithOvertime);
        self::assertSame(0, $terms->sickPay()?->termsOf('etam')['carenceDays'] ?? null, '« Dues dès le premier jour d’absence ».');

        // Art. 3.4, 4.2, 4.5, 4.8.
        self::assertSame([['months' => 2, 'renewalMonths' => 2, 'fromCoefficient' => null, 'untilCoefficient' => 250], ['months' => 3, 'renewalMonths' => 3, 'fromCoefficient' => 275, 'untilCoefficient' => null]], $terms->trialPeriod()?->rangesByCategory['etam'] ?? null);
        self::assertSame(400, $terms->notice()?->fromCoefficient['etam']['coefficient'] ?? null);
        $dismissal = $terms->dismissalIndemnity();
        self::assertSame([], $dismissal?->bands);
        self::assertSame([false, true], [$dismissal->byCategory['etam']->byTotalSeniority, $dismissal->byCategory['executives']->byTotalSeniority]);
        self::assertSame(['conventional_dismissal', false], [$terms->retirementIndemnity()?->mandatoryForm, $terms->retirementIndemnity()?->isOnLastSalary()]);
        self::assertSame('0.5', (string) $terms->health()?->employerMinimum->strippedOfTrailingZeros());
    }

    /** Annexe I before avenant n° 8, then the avenant from 1 July 2026. */
    public function testTheProvidentRatesAndTheModalitiesFollowTheirDates(): void
    {
        $rates = static function (string $day): array {
            $branch = AgreementTerms::at(self::agreement('1486'), self::withAgreement($day, '1486'))->provident()?->branch;

            return [(string) ($branch['tranche1'] ?? '')->strippedOfTrailingZeros(), (string) ($branch['tranche2'] ?? '')->strippedOfTrailingZeros()];
        };
        self::assertSame(['0.0074', '0.0113'], $rates('2026-06-30'));
        self::assertSame(['0.0085', '0.011'], $rates('2026-07-31'));

        $minLevel = static fn (string $day): ?string => AgreementTerms::at(self::agreement('1486'), self::withAgreement($day, '1486'))->workingTimeForfaits()?->modality('modalite_3')?->minLevel;
        self::assertSame(['IC3.1', 'IC2.3'], [$minLevel('2024-06-30'), $minLevel('2024-07-01')]);
    }

    /** @param list<string> $path */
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

    /** @return iterable<string, array{string, list<string>, mixed, string}> */
    public static function faults(): iterable
    {
        yield 'modality: a percent under 100' => ['working_time_forfaits', ['missions', 'minimum_percent'], '95', 'value.missions.minimum_percent'];
        yield 'modality: an unknown level' => ['working_time_forfaits', ['autonomy', 'eligibility', 'min_level'], 'IC9', 'value.autonomy.eligibility.min_level : niveau inconnu de la grille'];
        yield 'modality: an unknown category' => ['working_time_forfaits', ['standard', 'eligibility', 'categories'], ['workers'], 'value.standard.eligibility.categories'];
        yield 'modality: an unknown salary' => ['working_time_forfaits', ['missions', 'eligibility', 'min_salary'], 'smic', 'value.missions.eligibility.min_salary'];
        yield 'provident: a rate missing' => ['provident', ['rates'], ['tranche_1' => '0.85'], 'value.rates'];
        yield 'health: no share' => ['health', ['employer_percent_min'], null, 'value.employer_percent_min'];
        yield 'trial: a range without months' => ['trial_period', ['etam'], [['until_coefficient' => '250', 'renewal_months' => '2']], 'value.etam.0'];
        yield 'notice: a threshold without coefficient' => ['notice', ['etam', 'from_coefficient'], ['months' => '2'], 'value.etam.from_coefficient'];
        yield 'dismissal: an unknown reference' => ['dismissal_indemnity', ['executives', 'reference'], 'last_month', 'value.executives.reference'];
        yield 'retirement: an unknown reference' => ['retirement_indemnity', ['departure', 'reference'], 'last_month', 'value.departure.reference'];
        yield 'bonus: another payment' => ['holiday_bonus', ['paid_with'], 'june', 'value.paid_with'];
    }

    /** @return array<array-key, mixed> the last value of the file */
    private static function value(string $type): array
    {
        $value = null;
        foreach (self::agreementFile('1486')->entries as $entry) {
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
        return AgreementClauseForms::problems(AgreementClauseType::from($type), $value, self::agreement('1486')->getCategoryCodes(), self::agreement('1486')->getLevelCodes());
    }
}
