<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * An executive of IDCC 2216 under a forfait in days (step 9E.5): the salary of the month with no hour counted - no paid break, no
 * overtime -, and a SMIC of reference by the days of the forfait out of 218 (D241-7 IV of the Code de la sécurité sociale). Figures of
 * `reference/bulletins_2216.py`.
 */
final class PayslipForfaitDaysTest extends TestCase
{
    use Agreement2216Fixture;

    public function testAMonth(): void
    {
        $payslip = $this->payslip('2026-07-31', '3600.00', '151.67', employee: self::boss(216));

        self::assertSame([], self::line($payslip, '1050'));
        self::assertSame(['3600.00', '756.35', '1426.40', '194.40', '0.0540', '1806.30', '2843.65', '2947.79', '88.43', '2755.22'], self::figures($payslip));
        self::assertStringContainsString('× 216 ÷ 218 (forfait annuel en jours', (string) $payslip->row('2900')?->explanation->base);
    }

    /** From 218 days on, the text's whole year: the SMIC of reference is whole. */
    public function testAWholeForfait(): void
    {
        self::assertSame('1823.03', (string) $this->payslip('2026-07-31', '3600.00', '151.67', employee: self::boss(218))->generalReduction?->smic->toDecimal());
    }

    public function testNoOvertime(): void
    {
        $this->expectExceptionMessage('pas d’heures supplémentaires pour un salarié en forfait jours (« 216 jours par an »)');
        $this->payslip('2026-07-31', '3600.00', '151.67', variables: new PayslipVariables(quantities: ['1100' => BigDecimal::of('4')], absenceMethod: AbsenceMethod::AverageHours), employee: self::boss(216));
    }

    private static function boss(int $days): PayslipEmployee
    {
        return new PayslipEmployee('Cadre', true, ContractType::Permanent, '151.67', Money::euros('3600.00'), BigDecimal::of('3'), new \DateTimeImmutable('2026-02-02'), forfaitDays: $days);
    }
}
