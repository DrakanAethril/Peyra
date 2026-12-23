<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * IDCC 1486 on the payslip (step 9C.1): the holiday bonus of 10 % of all the paid leave pay, the compensatory indemnity of
 * an employee who leaves included (art. 7.3 as Peyra spreads it), and the overtime a forfait counted in days refuses
 * (agreement of 22 June 1999, art. 4). Expected amounts worked out by hand.
 */
final class PayslipAgreementModalitiesTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testTheBonusCountsTheCompensatoryIndemnityOfAResignation(): void
    {
        // Leave taken 1 008,00; 5 days left: 546,78, the tenth without the bonus (the case of 3222, PayslipAgreementHolidaysTest).
        // Bonus: (1 008,00 + 546,78) × 10 % = 155,478 → 155,48.
        $payslip = $this->payslip(null, new PayslipVariables(paidLeave: new PaidLeave('70', '10', '25', Money::euros('25200.00')), compensatoryLeave: new PaidLeave('35', '5', '25', Money::euros('25200.00'))), leaves: true);

        $bonus = $payslip->row('1350');
        self::assertNotNull($bonus);
        self::assertSame(['546.78', '1554.78', '155.48'], [(string) $payslip->row('1320')?->employeeAmount->toDecimal(), (string) $bonus->base, (string) $bonus->employeeAmount->toDecimal()]);
        self::assertStringContainsString('indemnité compensatrice comprise', $bonus->explanation->rate);
        self::assertCount(1, array_filter($payslip->rows, static fn ($row): bool => '1350' === $row->code));
    }

    public function testTheBonusOnTheCompensatoryIndemnityAlone(): void
    {
        $payslip = $this->payslip(null, new PayslipVariables(compensatoryLeave: new PaidLeave('35', '5', '25', Money::euros('22000.00'))), leaves: true);

        // The better of 35 h × 13,8458 = 484,60 and (22 000,00 + 2 100,00) × 5 ÷ 25 ÷ 10 = 482,00; 10 % = 48,46.
        self::assertSame(['484.60', '48.46'], [(string) $payslip->row('1320')?->employeeAmount->toDecimal(), (string) $payslip->row('1350')?->employeeAmount->toDecimal()]);
    }

    public function testAForfaitInDaysPaysNoOvertime(): void
    {
        $overtime = new PayslipVariables(quantities: ['1100' => BigDecimal::of('4')]);
        foreach ([null, 'modalite_1', 'modalite_2'] as $modality) {
            self::assertNotNull($this->payslip($modality, $overtime)->row('1100'), 'Counted in hours: overtime is paid.');
        }
        self::assertSame('2100.00', (string) $this->payslip('modalite_3', new PayslipVariables(quantities: ['1100' => BigDecimal::zero()]))->gross->toDecimal());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Rubrique 1100 : pas d’heures supplémentaires pour un salarié en forfait jours (« Modalité 3, autonomie complète »).');
        $this->payslip('modalite_3', $overtime);
    }

    public function testAForcedOvertimeIsRefusedToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->payslip('modalite_3', new PayslipVariables(), new PayslipAdjustments(added: ['1100'], forced: ['1100' => new PayslipForcing(employeeAmount: Money::euros('50.00'))]));
    }

    private function payslip(?string $modality, PayslipVariables $variables, ?PayslipAdjustments $adjustments = null, bool $leaves = false): Payslip
    {
        $regulatory = self::withAgreement('2026-08-31', '1486');
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2100.00'), BigDecimal::of('2.1'), new \DateTimeImmutable('2024-09-01'), $leaves ? new \DateTimeImmutable('2026-08-31') : null, $leaves ? ExitReason::Resignation : null, $leaves ? new \DateTimeImmutable('2026-07-31') : null);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $regulatory, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), AgreementTerms::at(self::agreement('1486'), $regulatory), 'E2.1', 'etam', $modality));
    }
}
