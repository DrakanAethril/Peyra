<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementSchemes;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The provident scheme of IDCC 1979 on the payslip (step 9D.5; avenant n° 1, art. 18.5): 0,86 % of tranche 1, half each, for all the
 * staff, executives included. For an executive the employer's half counts in the 1,50 % of tranche 1 they are due, as in 9C.3. The
 * meals are in the gross pay, so in the base. Ceiling of 2026: 4 005,00 a month. Amounts worked out by hand.
 */
final class PayslipHcrProvidentTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheMealsAreInTheBase(): void
    {
        // 2 047,55 + 281,41 (17,33 h at 110 %) + 106,29 (6 h) + 44,29 (2 h) + 191,40 of 44 meals = 2 670,94; 0,43 % = 11,485.
        $payslip = $this->payslip('2047.55', quantities: ['1411' => '44', '1102' => '6', '1110' => '2']);

        self::assertSame(['2670.94', '0.43', '11.49', '0.43', '11.49'], $this->line($payslip, '2052'));
        self::assertNull($payslip->row('2054'));
        self::assertNull($payslip->row('2050'));
        $line = $payslip->row('2052')?->explanation;
        self::assertSame(['agreement.idcc_1979.provident', 'rates.tranche_1'], [$line?->source?->key, $line?->source?->path]);
    }

    public function testAnExecutiveAboveTheCeiling(): void
    {
        // 5 000,00: tranche 1 4 005,00; 0,43 % = 17,2215. The rest of the minimum: 1,50 − 0,43 = 1,07 %, 42,8535.
        $payslip = $this->payslip('5000.00', executive: true, hours: '151.67');

        self::assertSame(['4005.00', '0.43', '17.22', '0.43', '17.22'], $this->line($payslip, '2052'));
        self::assertSame(['4005.00', null, '0.00', '1.07', '42.85'], $this->line($payslip, '2050'));
        self::assertNull($payslip->row('2054'), 'Nothing on tranche 2: the text names tranche 1.');
        $checks = AgreementSchemes::of($this->terms(), $payslip->rows);
        self::assertSame([], array_filter(array_column($checks, 'fault')));
    }

    /** An apprentice pays the branch's contribution on the whole salary: the exemption of 50 % of the SMIC is the law's ones'. */
    public function testAnApprentice(): void
    {
        // 820,00 × 0,43 % = 3,526.
        $payslip = $this->payslip('820.00', hours: '151.67', contract: ContractType::Apprenticeship);

        self::assertSame(['820.00', '0.43', '3.53', '0.43', '3.53'], $this->line($payslip, '2052'));
    }

    private function terms(): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('1979'), self::withAgreement('2026-07-31', '1979'));
    }

    /** @param array<int|string, string> $quantities */
    private function payslip(string $salary, bool $executive = false, string $hours = '169', array $quantities = [], ContractType $contract = ContractType::Permanent): Payslip
    {
        $regulatory = self::withAgreement('2026-07-31', '1979');
        $employee = new PayslipEmployee('Salarié', $executive, $contract, $hours, Money::euros($salary), BigDecimal::of('3'), new \DateTimeImmutable('2025-09-01'), contractEndsOn: ContractType::Apprenticeship === $contract ? new \DateTimeImmutable('2027-08-31') : null, bornOn: new \DateTimeImmutable('2009-02-02'));
        $variables = new PayslipVariables(quantities: array_map(BigDecimal::of(...), $quantities), absenceMethod: AbsenceMethod::AverageHours);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $regulatory, self::standardPlan(true), new PayslipEstablishment('8.69', '2.1', null, $hours), PayslipYearToDate::none(), agreement: $this->terms()));
    }

    /** @return array{?string, ?string, string, ?string, ?string} base, employee's rate and amount, employer's */
    private function line(Payslip $payslip, string $code): array
    {
        $row = $payslip->row($code);
        self::assertNotNull($row, $code);
        $rate = static fn (?BigDecimal $value): ?string => null === $value ? null : (string) $value->strippedOfTrailingZeros();

        return [null === $row->base ? null : (string) $row->base->toScale(2), $rate($row->employeeRate), (string) $row->employeeAmount->toDecimal(), $rate($row->employerRate), null === $row->employerAmount ? null : (string) $row->employerAmount->toDecimal()];
    }
}
