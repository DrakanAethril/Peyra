<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementClauseForms;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Regulatory\InvalidRegulatoryFile;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forms IDCC 2216 brings (step 9E.1): its delivered file is read whole, each clause typed with what its article says, and a fault
 * in a field of a new form is refused with its path. Texts read on 2026-12-24 in the DILA's open data (KALI): the convention of
 * 12 July 2001, its annexes I to III, the avenants n° 69 (provident), 95 and 99 (grids).
 */
final class AgreementClauseForms2216Test extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheFileIsReadWhole(): void
    {
        $file = self::agreementFile('2216');

        self::assertSame(['2216', 13, 10], [$file->idcc, \count($file->levels), \count($file->entries)]);
        self::assertSame([], array_filter($file->entries, static fn ($entry): bool => !$entry->entry->verified));
        // Read back from the column, the level a reception period opens on is still there.
        self::assertSame(['level' => '2B', 'after_months' => 6, 'after_promotion' => ['from' => '1B', 'after_months' => 3]], self::agreement('2216')->getLevel('2A')?->becomes);
        self::assertNull(self::agreement('2216')->getLevel('2B')?->becomes);
        self::assertNull(self::agreement('3222')->getLevels()[0]->becomes);
    }

    public function testEveryClauseIsTyped(): void
    {
        $terms = $this->terms('2026-09-30');
        $present = [AgreementClauseType::MinimumWage, AgreementClauseType::PaidBreak, AgreementClauseType::AnnualBonus, AgreementClauseType::SickPay, AgreementClauseType::Provident, AgreementClauseType::TrialPeriod, AgreementClauseType::Notice, AgreementClauseType::DismissalIndemnity, AgreementClauseType::RetirementIndemnity];
        foreach (AgreementClauseType::cases() as $type) {
            self::assertSame(\in_array($type, $present, true), $terms->has($type), $type->value);
        }

        // Avenant n° 99, art. 1 and 3.
        $minimum = $terms->minimumWage();
        self::assertSame(['13.608', '216703', '2817100', '7.58', 216], [(string) $minimum?->rateFor('5'), (string) $minimum?->amountFor('5')?->cents, (string) $minimum?->annualFor('5')?->cents, (string) $minimum?->breakHours, $minimum?->forfaitDays]);
        self::assertSame([0, 4_023_000, 36, 4_179_000], [$minimum?->forfaitAnnual['7'][0]['fromMonths'], $minimum?->forfaitAnnual['7'][0]['amount']->cents, $minimum?->forfaitAnnual['7'][1]['fromMonths'], $minimum?->forfaitAnnual['7'][1]['amount']->cents]);
        self::assertNull($minimum?->rateFor('9'));

        // Art. 5.2.1, b.
        self::assertSame(['7.58', '6.50', '0.80'], array_map(static fn (string $hours): string => (string) $terms->paidBreak()?->hoursOf(BigDecimal::of($hours)), ['151.67', '130', '16']));

        // Art. 3.6.
        $bonus = $terms->annualBonus();
        self::assertSame(['1', 11, 12, 12, 10], [(string) $bonus?->rate->strippedOfTrailingZeros(), $bonus?->referenceMonth, $bonus?->paymentMonth, $bonus?->seniorityMonths, $bonus?->neutralDays]);

        // Art. 7.4 and annexes, art. 3: Agreement2216SickPayTest.
        self::assertTrue($terms->sickPay()?->readsTheNature());

        // Art. 13.9.
        $provident = $terms->provident()?->nonExecutives;
        self::assertSame(['0.0056', '0.0031', '0.0025', '0.015', 12], [...array_map(static fn (string $rate): string => (string) ($provident[$rate] ?? null)?->strippedOfTrailingZeros(), ['rate', 'employerRate', 'employeeRate', 'executivesRate']), $provident['seniorityMonths'] ?? null]);

        // Annexes, art. 2, 5, 7 and 8.
        self::assertSame([['months' => 2, 'renewalMonths' => 0], ['months' => 3, 'renewalMonths' => 2], ['months' => 4, 'renewalMonths' => 4, 'monthsByAgreement' => 6]], array_values($terms->trialPeriod()->byCategory ?? []));
        $dismissal = $terms->dismissalIndemnity();
        self::assertSame([true, false], [$dismissal?->of('employees')?->legal, $dismissal?->of('executives')?->legal]);
        self::assertSame(['1/4', '1/3', 50, '0.2'], [(string) $dismissal?->of('executives')?->below5Years, (string) $dismissal?->of('executives')?->beyond40Years, $dismissal?->of('employees')?->economicExtra['fromAge'] ?? null, (string) ($dismissal?->of('employees')?->economicExtra['rate'] ?? null)?->strippedOfTrailingZeros()]);
        self::assertSame([null, 2], [$dismissal?->of('supervisors')?->formerStatusYears, $dismissal?->of('executives')?->formerStatusYears]);
        $departure = $terms->retirementIndemnity();
        self::assertSame([5, 10, 6], [$departure?->departureSeniorityYearsMin, $departure?->departureByCategory['employees']['seniorityYearsMin'], $departure?->departureByCategory['executives']['capMonths']->toInt()]);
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
        yield 'minimum: a level without a rate' => ['minimum_wage', ['levels_without_minimum'], [], 'value.rates : le niveau « 9 »'];
        yield 'minimum: four decimals' => ['minimum_wage', ['rates', '1A'], '12.0205', 'value.rates.1A'];
        yield 'minimum: a month without the break' => ['minimum_wage', ['monthly_guaranteed', '1A'], '-5', 'value.monthly_guaranteed.1A'];
        yield 'minimum: a forfait of an unknown level' => ['minimum_wage', ['forfait_days_annual_minimum', 'amounts', '10'], [['from_months' => '0', 'amount' => '10']], 'value.forfait_days_annual_minimum.amounts.10'];
        yield 'break: another form' => ['paid_break', ['form'], 'minutes_per_day', 'value.form : forme pas encore construite « minutes_per_day »'];
        yield 'break: work' => ['paid_break', ['worked_time'], true, 'value.worked_time'];
        yield 'break: no rate' => ['paid_break', ['rate'], 'five', 'value.rate'];
        yield 'bonus: a month that is none' => ['annual_bonus', ['reference_month'], '13', 'value.reference_month'];
        yield 'bonus: another rule beyond' => ['annual_bonus', ['absences', 'beyond'], 'nothing', 'value.absences.beyond : forme pas encore construite « nothing »'];
        yield 'bonus: in the tenth' => ['annual_bonus', ['excluded_from_leave_pay'], false, 'value.excluded_from_leave_pay'];
        yield 'sick pay: an unknown case' => ['sick_pay', ['no_carence_when'], ['holiday'], 'value.no_carence_when.0'];
        yield 'sick pay: half a day' => ['sick_pay', ['by_category', 'executives', 'bands', 0, 'work_accident_extra_days'], '1.5', 'value.by_category.executives.bands.0.work_accident_extra_days'];
        yield 'provident: shares that do not make the rate' => ['provident', ['non_executives', 'employee_rate'], '0.20', 'value.non_executives'];
        yield 'trial: an agreement shorter than the trial' => ['trial_period', ['executives', 'months_by_agreement'], '3', 'value.executives.months_by_agreement'];
        yield 'dismissal: an extra without an age' => ['dismissal_indemnity', ['employees', 'economic_dismissal_extra', 'from_age'], 'fifty', 'value.employees.economic_dismissal_extra.from_age'];
        yield 'dismissal: beyond forty years' => ['dismissal_indemnity', ['executives', 'beyond_40_years', 'outside_cap'], 'no', 'value.executives.beyond_40_years.outside_cap'];
        yield 'dismissal: the status lost' => ['dismissal_indemnity', ['executives', 'former_status_years'], 'two', 'value.executives.former_status_years'];
        yield 'retirement: a category missing' => ['retirement_indemnity', ['departure'], ['form' => 'bands_by_category', 'reference' => 'best_of_12_or_3'], 'value.departure'];
    }

    #[DataProvider('nextLevels')]
    public function testALevelNamesTheOneThatFollows(string $replacement, string $expected): void
    {
        $yaml = (string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-2216.yaml');
        $this->expectException(InvalidRegulatoryFile::class);
        $this->expectExceptionMessage($expected);

        AgreementFile::parse(str_replace('becomes: {level: 1B, after_months: 4}', 'becomes: '.$replacement, $yaml), 'idcc-2216.yaml');
    }

    /** @return iterable<string, array{string, string}> */
    public static function nextLevels(): iterable
    {
        yield 'no such level' => ['{level: 1C, after_months: 4}', '« becomes » nomme un autre niveau de sa catégorie'];
        yield 'another category' => ["{level: '5', after_months: 4}", '« becomes » nomme un autre niveau de sa catégorie'];
        yield 'no month' => ['{level: 1B}', '« becomes » : le niveau suivant et ses mois'];
        yield 'a promotion from nowhere' => ['{level: 1B, after_months: 4, after_promotion: {from: 0B, after_months: 2}}', '« after_promotion » nomme un niveau de la grille'];
    }

    private function terms(string $day): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('2216'), self::withAgreement($day, '2216'));
    }

    /** @return array<array-key, mixed> the last value of the file */
    private static function value(string $type): array
    {
        $value = null;
        foreach (self::agreementFile('2216')->entries as $entry) {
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
        $agreement = self::agreement('2216');

        return AgreementClauseForms::problems(AgreementClauseType::from($type), $value, $agreement->getCategoryCodes(), $agreement->getLevelCodes());
    }
}
