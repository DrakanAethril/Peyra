<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The indemnities of rupture of IDCC 2216 (step 9E.6; articles 7 and 8 of annexes I to III, read on 24/12/2026). Employees and
 * supervisors: the law's dismissal indemnity. Executives: a quarter of a month a year under five years at the dismissal, else 3/10 up to
 * ten years, 4/10 to twenty, 5/10 beyond, at most twelve months, and a third a year past forty years, on top. An economic dismissal
 * from fifty on: 20 % more. A retirement: 2/20 up to ten years, 3/20 then - 5/20 past twenty for an executive -, at most four months
 * (six), from ten years (five). Every amount worked out by hand.
 */
final class PayslipAgreement2216SeveranceTest extends TestCase
{
    use Agreement2216Fixture;

    #[DataProvider('dismissals')]
    public function testADismissal(string $category, ExitReason $reason, string $hiredOn, string $notifiedOn, string $reference, string $expected, bool $agreementWins, string $said): void
    {
        $row = $this->last($category, $reason, $hiredOn, $notifiedOn, $reference)->row(ExitReason::MandatoryRetirement === $reason ? '3120' : '3100');

        self::assertSame($expected, (string) $row?->employeeAmount->toDecimal());
        self::assertSame($agreementWins ? 'agreement.idcc_2216.dismissal_indemnity' : 'social.severance.exemption', $row?->explanation->source?->key);
        self::assertStringContainsString($said, str_replace(["\u{a0}", "\u{202f}"], ' ', implode(' ', [$row->explanation->formula, $row->explanation->base, $row->explanation->rate, ...$row->explanation->notes])));
    }

    /** @return iterable<string, array{string, ExitReason, string, string, string, string, bool, string}> category, reason, hire, notification, reference salary, amount, the agreement's */
    public static function dismissals(): iterable
    {
        // The contract ends on 31/08/2026. 139 months: 3 + 0,4 × 19/12 = 3,6333 months; the law: 2,5 + 19/36 = 3,0278 (10 900,00).
        yield 'an executive of eleven years' => ['executives', ExitReason::PersonalDismissal, '2015-01-05', '2026-06-01', '3600.00', '13080.00', true, '3/10 × 120 mois + 2/5 × 19 mois'];
        yield 'the same, economic, at 54' => ['executives', ExitReason::EconomicDismissal, '2015-01-05', '2026-06-01', '3600.00', '15696.00', true, 'majorée de 20,00 %, 15 696,00 €'];
        // 42 months at a quarter: the law's own amount.
        yield 'an executive of three years' => ['executives', ExitReason::PersonalDismissal, '2023-03-01', '2026-06-01', '3600.00', '3150.00', false, '1/4 sous 5 ans d’ancienneté à la notification'];
        // Four years and eleven months at the notification, 62 months at the end: a quarter for all of them.
        yield 'five years reached during the notice' => ['executives', ExitReason::PersonalDismissal, '2021-07-01', '2026-06-01', '3600.00', '4650.00', false, '1/4 × 62 mois'];
        // 512 months: 3 + 4 + 0,5 × 272/12 = 18,33, capped at 12, and 32/36 out of the cap: 12,8889 months, 46 400,00; the law: 2,5 + 392/36 = 48 200,00.
        yield 'an executive of forty-two years' => ['executives', ExitReason::PersonalDismissal, '1984-01-01', '2026-06-01', '3600.00', '48200.00', false, 'plus, hors plafond, 1/3 × 32 mois ÷ 12 au-delà de 40 ans'];
        yield 'the same, economic' => ['executives', ExitReason::EconomicDismissal, '1984-01-01', '2026-06-01', '3600.00', '55680.00', true, '46 400,00 €'];
        // 144 months: 2,5 + 2/3 = 6 333,33 on 2 000,00; 20 % more, 7 600,00.
        yield 'an employee' => ['employees', ExitReason::PersonalDismissal, '2014-09-01', '2026-06-01', '2000.00', '6333.33', false, 'renvoie à l’indemnité légale'];
        yield 'an employee, economic' => ['employees', ExitReason::EconomicDismissal, '2014-09-01', '2026-06-01', '2000.00', '7600.00', true, 'Licenciement économique à 54 ans'];
        yield 'an executive retired by the employer' => ['executives', ExitReason::MandatoryRetirement, '2015-01-05', '2026-06-01', '3600.00', '13080.00', true, 'au moins l’indemnité conventionnelle de licenciement'];
    }

    /** Born on 02/06/1976: 49 years on 01/06/2026, the day of the notification. */
    public function testNoRaiseUnderFifty(): void
    {
        self::assertSame('6333.33', (string) $this->last('employees', ExitReason::EconomicDismissal, '2014-09-01', '2026-06-01', '2000.00', '1976-06-02')->row('3100')?->employeeAmount->toDecimal());
        self::assertSame('7600.00', (string) $this->last('employees', ExitReason::EconomicDismissal, '2014-09-01', '2026-06-01', '2000.00', '1976-06-01')->row('3100')?->employeeAmount->toDecimal());
    }

    #[DataProvider('retirements')]
    public function testARetirement(string $category, string $hiredOn, string $reference, ?string $expected, string $source): void
    {
        $row = $this->last($category, ExitReason::Retirement, $hiredOn, '2026-02-02', $reference)->row('1520');

        self::assertSame($expected, null === $row ? null : (string) $row->employeeAmount->toDecimal());
        self::assertSame($source, $row->explanation->source->key ?? '');
    }

    /** @return iterable<string, array{string, string, string, ?string, string}> category, hire, reference salary, amount, source */
    public static function retirements(): iterable
    {
        $agreement = 'agreement.idcc_2216.retirement_indemnity';
        yield 'an executive of 22 years' => ['executives', '2004-03-01', '3600.00', '10800.00', $agreement]; // 1 + 1,5 + 0,5 months; the law 1,5
        yield 'an executive of 45 years' => ['executives', '1981-03-01', '3600.00', '21600.00', $agreement]; // 1 + 1,5 + 6,25: six months
        yield 'an executive of five years' => ['executives', '2021-03-01', '3600.00', '1800.00', $agreement]; // 0,5 month; the law nothing
        yield 'an executive of four years' => ['executives', '2022-03-01', '3600.00', null, ''];
        yield 'an employee of 25 years' => ['employees', '2001-03-01', '2000.00', '6500.00', $agreement]; // 1 + 2,25; the law 1,5
        yield 'an employee of 35 years' => ['supervisors', '1991-03-01', '2000.00', '8000.00', $agreement]; // 1 + 3,75: four months
        yield 'an employee of nine years' => ['employees', '2017-03-01', '2000.00', null, ''];
    }

    /** Art. 3.6.2, on the last payslip: nine months at 2 054,32, 18 488,88 ÷ 12; or the figure entered, 17 000,00 ÷ 12. */
    public function testTheAnnualBonusInProportion(): void
    {
        $bonus = new AgreementAnnualBonus($this->terms2216('2026-08-31')->annualBonus() ?? throw new \LogicException(), new \DateTimeImmutable('2025-12-01'), Money::euros('18488.88'), Money::zero(), until: new \DateTimeImmutable('2026-08-31'));
        $amount = fn (array $amounts): array => self::line($this->payslip('2026-08-31', '1956.54', '151.67', variables: new PayslipVariables(amounts: $amounts, absenceMethod: AbsenceMethod::AverageHours), bonus: $bonus), '1030');

        self::assertSame(['1540.74', '100', '1540.74'], $amount([]));
        self::assertSame(['1416.67', '100', '1416.67'], $amount(['1030' => Money::euros('17000.00')]));
    }

    private function last(string $category, ExitReason $reason, string $hiredOn, string $notifiedOn, string $reference, string $bornOn = '1972-01-15'): Payslip
    {
        $day = '2026-08-31';
        $employee = new PayslipEmployee('Salarié', 'executives' === $category, ContractType::Permanent, '151.67', Money::euros($reference), BigDecimal::of('3'), new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($day), $reason, new \DateTimeImmutable($notifiedOn), bornOn: new \DateTimeImmutable($bornOn));
        $variables = new PayslipVariables(severance: new Severance(Money::euros($reference), null, null), absenceMethod: AbsenceMethod::AverageHours);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::withAgreement($day, '2216'), self::standardPlan(true), new PayslipEstablishment('15', '2.1', null, '151.67'), PayslipYearToDate::none(), agreement: $this->terms2216($day), agreementCategory: $category));
    }
}
