<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Payroll\AgreementClauseType;
use App\Service\Payroll\Agreement\AgreementDefinition;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\ClauseValue;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatoryFileEntry;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigRational;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The clauses of IDCC 3222 in force on a pay day, read from the delivered file
 * (config/regulatory/conventions/idcc-3222.yaml). The amounts are the texts': art. 19 and the salary
 * agreements of 29 January 2025 (in force 1 March 2025), 8 April 2026 (1 May 2026) and 17 June 2026
 * (1 September 2026).
 */
final class AgreementTermsTest extends TestCase
{
    private static ?AgreementDefinition $definition = null;

    /** @return iterable<string, array{string, array<string, string>|null}> */
    public static function grids(): iterable
    {
        // Before the agreement of 29 January 2025 the file holds no grid: no minimum is read.
        yield 'veille de l’accord de 2025' => ['2025-02-28', null];
        // Accord du 29 janvier 2025, annexe : N1 1 802, N2E2 1 807, TAM-N5E3 2 053, C-N8E1 3 296.
        yield 'accord de 2025, premier jour' => ['2025-03-01', ['N1' => '1802.00', 'N2E2' => '1807.00', 'TAM-N5E3' => '2053.00', 'C-N8E1' => '3296.00']];
        yield 'accord de 2025, dernier jour' => ['2026-04-30', ['N1' => '1802.00', 'N2E2' => '1807.00', 'TAM-N5E3' => '2053.00', 'C-N8E1' => '3296.00']];
        // Accord du 8 avril 2026, applicable au 1er mai 2026 : N1 1 824, N2E2 1 828, TAM-N5E3 2 071, C-N8E1 3 326.
        yield 'accord d’avril 2026' => ['2026-05-01', ['N1' => '1824.00', 'N2E2' => '1828.00', 'TAM-N5E3' => '2071.00', 'C-N8E1' => '3326.00']];
        // Accord du 17 juin 2026, applicable au 1er septembre 2026 : N1 1 868, N2E2 1 872, TAM-N5E3 2 112, cadres inchangés.
        yield 'accord de juin 2026' => ['2026-09-01', ['N1' => '1868.00', 'N2E2' => '1872.00', 'TAM-N5E3' => '2112.00', 'C-N8E1' => '3326.00']];
    }

    /** @param array<string, string>|null $expected */
    #[DataProvider('grids')]
    public function testTheGridOfTheDay(string $day, ?array $expected): void
    {
        $terms = $this->termsOn($day);
        $minimum = $terms->minimumWage();

        if (null === $expected) {
            self::assertNull($minimum);
            self::assertNull($terms->seniorityBonus(), 'The seniority grid starts with the same agreement.');
            self::assertNotNull($terms->holidayBonus(), 'The clauses of the convention itself (2017) are there.');

            return;
        }
        self::assertNotNull($minimum);
        foreach ($expected as $level => $amount) {
            self::assertSame($amount, $minimum->amountFor($level)?->toDecimal()->__toString(), $level.' au '.$day);
        }
        self::assertCount(24, $minimum->amounts);
        self::assertSame('151.67', (string) $minimum->referenceHours);
        self::assertSame(['base_salary'], $minimum->comparedWith);
        self::assertNull($minimum->amountFor('N9'));
    }

    public function testEveryClauseIsTyped(): void
    {
        $terms = $this->termsOn('2026-11-30');

        foreach (AgreementClauseType::cases() as $type) {
            // The apprentices' own pay, the modalities of the working time and the branch health scheme are 1486's, the meals 1979's, the paid break and the annual bonus 2216's.
            self::assertSame(!\in_array($type, [AgreementClauseType::ApprenticePay, AgreementClauseType::WorkingTimeForfaits, AgreementClauseType::Health, AgreementClauseType::MealBenefit, AgreementClauseType::PaidBreak, AgreementClauseType::AnnualBonus], true), $terms->has($type), $type->value);
        }
        self::assertSame('3222', $terms->idcc);
        self::assertSame('2026-11-30', $terms->day->format('Y-m-d'));

        // Art. 20, annexe 1 : TAM-N5E3, 255,87 à 15 ans ; aucune grille pour les cadres.
        $seniority = $terms->seniorityBonus();
        self::assertNotNull($seniority);
        self::assertSame([3, 6, 9, 12, 15], $seniority->thresholdsYears);
        self::assertSame('minimum', $seniority->mode);
        self::assertTrue(Money::euros('255.87')->equals($seniority->amounts['TAM-N5E3'][4]));
        self::assertArrayNotHasKey('C-N8E1', $seniority->amounts);

        // Art. 21 : 20 % de l'indemnité de congés payés. Art. 25 : jour férié majoré de 100 %. Art. 22 : 25 % au moins.
        self::assertSame('0.2', (string) $terms->holidayBonus()?->rate->strippedOfTrailingZeros());
        self::assertSame('leave_taken', $terms->holidayBonus()?->paidWith);
        self::assertSame('1', (string) $terms->publicHolidays()?->workedPremiumRate->strippedOfTrailingZeros());
        self::assertFalse($terms->publicHolidays()?->cumulativeWithOvertime);
        self::assertSame('0.25', (string) $terms->overtimeBands()?->minimumRate->strippedOfTrailingZeros());
        self::assertSame('legal', $terms->overtimeBands()?->bands);

        // Art. 35 : ouvriers, carence de 3 jours, 90 jours à 100 % puis 60 à 75 % dès 5 ans ; art. 36 : cadres sans plafond.
        $sick = $terms->sickPay();
        self::assertNotNull($sick);
        self::assertSame(12, $sick->seniorityMonths);
        self::assertSame(3, $sick->byCategory['workers']['carenceDays']);
        self::assertTrue($sick->byCategory['workers']['carenceWorkedDays'], 'Art. 35 : « 4e jour habituellement travaillé ».');
        self::assertFalse($sick->byCategory['executives']['carenceWorkedDays']);
        self::assertSame(150, $sick->byCategory['workers']['capDays12Months']);
        self::assertNull($sick->byCategory['executives']['capDays12Months']);
        $fiveYears = $sick->byCategory['workers']['bands'][1];
        self::assertSame([5, null], [$fiveYears['fromYears'], $fiveYears['toYears']]);
        self::assertSame([[90, '1'], [60, '0.75']], array_map(static fn (array $p): array => [$p['days'], (string) $p['rate']->strippedOfTrailingZeros()], $fiveYears['periods']));

        self::assertFalse($terms->provident()?->branchRegime);
        // Art. 14 : TAM, 3 mois renouvelables 2 mois. Art. 49 : cadres, 3 mois de préavis.
        self::assertSame(['months' => 3, 'renewalMonths' => 2], $terms->trialPeriod()?->byCategory['supervisors']);
        $notice = $terms->notice();
        self::assertNotNull($notice);
        self::assertSame('longest_with_legal', $notice->rule);
        self::assertSame(['workers', 'supervisors', 'executives'], array_keys($notice->byCategory), 'The rule is no category.');
        self::assertSame('3', (string) $notice->byCategory['executives']['dismissal'][0]['months']);
        self::assertSame('1', (string) $notice->byCategory['workers']['resignation'][0]['months']);
    }

    public function testTheThirdsOfTheIndemnitiesAreExact(): void
    {
        $terms = $this->termsOn('2026-11-30');

        // Art. 50 : 1/5 de mois par année jusqu'à 10 ans, 1/3 de 10 à 20 ans, 1/2 au-delà ; plafond 12 mois. Le fichier écrit 0.333333.
        $dismissal = $terms->dismissalIndemnity();
        self::assertNotNull($dismissal);
        self::assertSame(['1/5', '1/3', '1/2'], array_map(static fn (array $band): string => (string) $band['monthsPerYear'], $dismissal->bands));
        self::assertTrue(BigRational::ofFraction(1, 3)->isEqualTo($dismissal->bands[1]['monthsPerYear']));
        self::assertSame('12', (string) $dismissal->capMonths);
        self::assertSame(8, $dismissal->seniorityMonths);
        self::assertSame('best_of_12_or_3', $dismissal->reference);

        // Art. 51 : 1 mois à 10 ans, 1,5 à 15 ans, 2,5 à 20 ans, 4 à 30 ans. Art. 52 : mise à la retraite = indemnité légale.
        $retirement = $terms->retirementIndemnity();
        self::assertNotNull($retirement);
        self::assertSame(['1', '3/2', '5/2', '4'], array_map(static fn (array $t): string => (string) $t['months'], $retirement->departureThresholds));
        self::assertSame(10, $retirement->departureSeniorityYearsMin);
        self::assertSame('legal_dismissal', $retirement->mandatoryForm);
    }

    public function testAThirdIsReadOnlyFromSixDecimals(): void
    {
        self::assertSame('2/3', (string) ClauseValue::fraction('0.666667'));
        self::assertSame('4/3', (string) ClauseValue::fraction('1.333333'));
        self::assertSame('1/3', (string) ClauseValue::fraction('0.3333333'));
        self::assertSame('33/100', (string) ClauseValue::fraction('0.33'));
        self::assertSame('333331/1000000', (string) ClauseValue::fraction('0.333331'));
    }

    public function testAValueOutOfItsFormIsRefused(): void
    {
        $agreement = CollectiveAgreement::fromDefinition(self::definition(), new \DateTimeImmutable('2026-12-06 10:00'));
        $file = self::definition()->entries[0]->entry;
        $broken = new RegulatoryFileEntry($file->key, $file->label, ['form' => 'daily_rate'], $file->unit, $file->effectiveFrom, null, null, false, null);

        $this->expectException(MissingRegulatoryValue::class);
        $this->expectExceptionMessage('forme pas encore construite « daily_rate »');
        AgreementTerms::at($agreement, new RegulatorySnapshot(new \DateTimeImmutable('2025-06-01'), [$file->key => RegulatoryValue::fromFile($broken, 2025, new \DateTimeImmutable('2026-12-06 10:00'))]));
    }

    private function termsOn(string $day): AgreementTerms
    {
        $definition = self::definition();
        $now = new \DateTimeImmutable('2026-12-06 10:00');
        $date = new \DateTimeImmutable($day);
        // The reading RegulatoryReader makes: for each key, the latest effective date not after the day.
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce));
    }

    private static function definition(): AgreementDefinition
    {
        return self::$definition ??= AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml');
    }
}
