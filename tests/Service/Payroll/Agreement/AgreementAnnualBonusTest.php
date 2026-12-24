<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Payslip\LastPayslipEntries;
use App\Service\Payroll\Payslip\PayslipElementField;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whom the annual bonus of IDCC 2216 is paid to in December and what a month of base pay is worth (step 9E.3; art. 3.6 and 6.4.3), from
 * the fiche alone. Amounts worked out by hand.
 */
final class AgreementAnnualBonusTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAPartTimeContractOfThirtyHours(): void
    {
        $bonus = self::bonus(self::employee('2022-05-02', ['2022-05-02' => ['130', '1592.50']]));

        self::assertSame(['1592.50', '79.63', '1672.13', '2026-11-01'], self::amounts($bonus));
        self::assertNull($bonus?->averageHours);
    }

    /** 24 hours a week until May, 30 since June: (6 × 104 + 6 × 130) ÷ 12 = 117 hours at 12,25, and 5,85 of break. */
    public function testThePartTimeHoursAreTheYearsAverage(): void
    {
        $bonus = self::bonus(self::employee('2022-05-02', ['2022-05-02' => ['104', '1274.00'], '2026-06-01' => ['130', '1592.50']]));

        self::assertSame(['1433.25', '71.66', '1504.91', '2026-11-01'], self::amounts($bonus));
        self::assertSame('117.00', (string) $bonus?->averageHours);
    }

    /** A full-time contract is paid the salary of November, whatever it was before; the apprentice like the others. */
    public function testTheSalaryOfNovember(): void
    {
        self::assertSame(['1956.54', '97.78', '2054.32', '2026-11-01'], self::amounts(self::bonus(self::employee('2022-05-02', ['2022-05-02' => ['151.67', '1900.00'], '2026-11-01' => ['151.67', '1956.54'], '2026-12-01' => ['151.67', '2500.00']]))));
        self::assertSame(['1000.00', '49.98', '1049.98', '2026-11-01'], self::amounts(self::bonus(self::employee('2025-09-01', ['2025-09-01' => ['151.67', '1000.00']], ContractType::Apprenticeship))));
    }

    #[DataProvider('contracts')]
    public function testWhoIsPaid(string $hiredOn, string $month, ?ExitReason $reason, ?string $exitOn, bool $paid, bool $inPart): void
    {
        $employee = self::employee($hiredOn, [$hiredOn => ['151.67', '1956.54']]);
        if (null !== $exitOn) {
            $employee->leave($reason, new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable($exitOn));
        }

        $bonus = self::bonus($employee, $month);
        self::assertSame([$paid, $inPart], [null !== $bonus, null !== $bonus?->until]);
    }

    /** @return iterable<string, array{string, string, ?ExitReason, ?string, bool, bool}> hire, month, exit, paid, owed in part */
    public static function contracts(): iterable
    {
        yield 'hired in March' => ['2026-03-02', '2026-12-01', null, null, false, false];
        yield 'a year on 31 December' => ['2025-12-31', '2026-12-01', null, null, true, false];
        yield 'a year on 1 January' => ['2026-01-01', '2026-12-01', null, null, false, false];
        yield 'November' => ['2022-05-02', '2026-11-01', null, null, false, false];
        yield 'resigned on 15 December' => ['2022-05-02', '2026-12-01', ExitReason::Resignation, '2026-12-15', false, false];
        yield 'resigned on 31 December' => ['2022-05-02', '2026-12-01', ExitReason::Resignation, '2026-12-31', true, false];
        yield 'retired in August' => ['2022-05-02', '2026-08-01', ExitReason::Retirement, '2026-08-31', true, true];
        yield 'retired in August, the month before' => ['2022-05-02', '2026-07-01', ExitReason::Retirement, '2026-08-31', false, false];
        yield 'dismissed in August' => ['2022-05-02', '2026-08-01', ExitReason::PersonalDismissal, '2026-08-31', false, false];
        yield 'retired on 31 December' => ['2022-05-02', '2026-12-01', ExitReason::Retirement, '2026-12-31', true, false];
        yield 'an economic dismissal in the first year' => ['2026-01-05', '2026-08-01', ExitReason::EconomicDismissal, '2026-08-31', false, false];
    }

    /**
     * Art. 3.6.2: the base pay of the period of reference, whose twelfth is paid - 2 054,32 a month, break included; 15 days of August
     * are 2 054,32 × 15 ÷ 31 = 994,03.
     */
    #[DataProvider('departures')]
    public function testABonusInProportion(string $hiredOn, string $exitOn, string $from, string $until, string $basePay): void
    {
        $employee = self::employee($hiredOn, [$hiredOn => ['151.67', '1956.54']]);
        $employee->leave(ExitReason::Retirement, new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable($exitOn));
        $bonus = self::bonus($employee, substr($exitOn, 0, 8).'01');

        self::assertSame([$from, $until, $basePay], [$bonus?->reference->format('Y-m-d'), $bonus?->until?->format('Y-m-d'), (string) $bonus?->base->toDecimal()]);
    }

    /** @return iterable<string, array{string, string, string, string, string}> hire, exit, period of reference, base pay */
    public static function departures(): iterable
    {
        yield 'nine months' => ['2022-05-02', '2026-08-31', '2025-12-01', '2026-08-31', '18488.88'];
        yield 'eight and a half' => ['2022-05-02', '2026-08-15', '2025-12-01', '2026-08-15', '17428.59'];
        yield 'in December, before the payment' => ['2022-05-02', '2026-12-15', '2025-12-01', '2026-11-30', '24651.84'];
        yield 'in January, since the last payment' => ['2022-05-02', '2027-01-31', '2026-12-01', '2027-01-31', '4108.64'];
        yield 'hired inside the period' => ['2026-01-01', '2027-01-31', '2026-12-01', '2027-01-31', '4108.64'];
    }

    /** In proportion, its base pay alone is asked. */
    public function testTheElementsOfABonusInProportion(): void
    {
        $keys = array_values(array_map(static fn (PayslipElementField $field): string => $field->key(), array_filter(PayslipElementFields::of(self::standardPlan(true), LastPayslipEntries::none()->withAnnualBonus(true, true)), static fn (PayslipElementField $field): bool => '1030' === $field->code)));

        self::assertSame(['amount.1030'], $keys);
    }

    /** The two fields are asked in the month of the bonus alone. */
    public function testTheElementsOfTheMonth(): void
    {
        $keys = static fn (?LastPayslipEntries $last): array => array_values(array_map(static fn (PayslipElementField $field): string => $field->key(), array_filter(PayslipElementFields::of(self::standardPlan(true), $last), static fn (PayslipElementField $field): bool => '1030' === $field->code)));

        self::assertSame(['quantity.1030', 'amount.1030'], $keys(LastPayslipEntries::none()->withAnnualBonus(true)));
        self::assertSame([], $keys(LastPayslipEntries::none()));
        self::assertSame([], $keys(null));
        self::assertFalse(LastPayslipEntries::none()->withAnnualBonus(true)->any(), 'It is not the end of a contract.');
    }

    /** @return list<string>|null */
    private static function amounts(?AgreementAnnualBonus $bonus): ?array
    {
        return null === $bonus ? null : [(string) $bonus->base->toDecimal(), (string) $bonus->break->toDecimal(), (string) $bonus->month()->toDecimal(), $bonus->reference->format('Y-m-d')];
    }

    private static function bonus(Employee $employee, string $month = '2026-12-01'): ?AgreementAnnualBonus
    {
        return AgreementAnnualBonus::of(self::agreement('2216'), self::terms(), $employee, new \DateTimeImmutable($month));
    }

    private static function terms(): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('2216'), self::withAgreement('2026-12-31', '2216'));
    }

    /** @param non-empty-array<string, array{string, string}> $terms monthly hours and base salary by first day */
    private static function employee(string $hiredOn, array $terms, ContractType $contract = ContractType::Permanent): Employee
    {
        $employee = new Employee((new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor(), 'P07', 'Aubry', 'Léna', Sex::Female, new \DateTimeImmutable('1999-04-18'), $contract, new \DateTimeImmutable($hiredOn));
        foreach ($terms as $from => [$hours, $salary]) {
            new EmploymentTerms($employee, new \DateTimeImmutable($from), 'Hôtesse de caisse', '', false, '151.67' === $hours ? WorkingTime::FullTime : WorkingTime::PartTime, $hours, Money::euros($salary));
        }

        return $employee;
    }
}
