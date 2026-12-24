<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A payslip under IDCC 2216, with no database, and the figures `reference/bulletins_2216.py` prints for it: an establishment of 15
 * employees, a work accident rate of 2,1 %, no mobility contribution, a withholding rate of 3 %. Hired
 * in February 2026: less than a year, the branch's provident contribution is not due yet.
 */
trait Agreement2216Fixture
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** @param array<int|string, string> $quantities */
    private function payslip(string $day, string $salary, string $hours, array $quantities = [], ?PayslipAdjustments $adjustments = null, bool $executive = false, string $hiredOn = '2026-02-02', ContractType $contract = ContractType::Permanent, ?PayslipYearToDate $yearToDate = null, ?PayslipVariables $variables = null, ?PayslipEmployee $employee = null, ?AgreementAnnualBonus $bonus = null): Payslip
    {
        $employee ??= new PayslipEmployee('Salarié', $executive, $contract, $hours, Money::euros($salary), BigDecimal::of('3'), new \DateTimeImmutable($hiredOn));
        $variables ??= new PayslipVariables(quantities: array_map(BigDecimal::of(...), $quantities), absenceMethod: AbsenceMethod::AverageHours);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::withAgreement($day, '2216'), self::standardPlan(true), new PayslipEstablishment('15', '2.1', null, '151.67'), $yearToDate ?? PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), $this->terms2216($day), agreementCategory: $executive ? 'executives' : 'employees', annualBonus: $bonus));
    }

    /** The bonus of December 2026 on a month of base pay and its break. */
    private function bonus(string $base, string $break, ?string $averageHours = null): AgreementAnnualBonus
    {
        return new AgreementAnnualBonus($this->terms2216('2026-12-31')->annualBonus() ?? throw new \LogicException(), new \DateTimeImmutable('2026-11-01'), Money::euros($base), Money::euros($break), null === $averageHours ? null : BigDecimal::of($averageHours));
    }

    private function terms2216(string $day): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('2216'), self::withAgreement($day, '2216'));
    }

    /** @return list<string> quantity, rate and amount of a line, empty without it */
    private static function line(Payslip $payslip, string $code): array
    {
        $row = $payslip->row($code);

        return null === $row ? [] : [(string) $row->base, (string) $row->employeeRate, (string) $row->employeeAmount->toDecimal()];
    }

    /** @return list<string> as the script prints them: gross, employee's contributions, employer's (reduction deducted), general reduction, its coefficient, its SMIC, net before tax, taxable, withheld, net paid */
    private static function figures(Payslip $payslip): array
    {
        $totals = $payslip->totals;
        $money = static fn (?Money $amount): string => (string) ($amount ?? Money::zero())->toDecimal();

        return [
            $money($payslip->gross), $money($totals->employeeContributions), $money($totals->employerContributions), $money($payslip->generalReduction?->amount), (string) ($payslip->generalReduction->coefficient ?? '0'),
            $money($payslip->generalReduction?->smic), $money($totals->netSocial), $money($totals->netTaxable), $money($totals->withholdingTax), $money($totals->netPay),
        ];
    }
}
