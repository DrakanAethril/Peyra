<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The indemnities of the end of a contract under IDCC 1979 (step 9D.1): the law's for the employees and the agents de maîtrise
 * (art. 32 and 33), the cadres' own at a voluntary retirement (avenant n° 1, art. 14). Every contract ends on 30/09/2026; amounts
 * worked out by hand.
 */
final class PayslipAgreementHcrSeveranceTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** D1237-1: half a month from ten years, one from fifteen, one and a half from twenty, two from thirty. */
    public function testAnEmployeesRetirementIsTheLaws(): void
    {
        // Twenty years: 2 400,00 × 1,5 = 3 600,00.
        $row = $this->leaving(ExitReason::Retirement, 'III-2', '2006-10-01', '2400.00');
        self::assertSame(['3600.00', false], [self::amount($row), str_starts_with((string) $row?->explanation->source?->key, 'agreement.')]);
        self::assertStringNotContainsString('conventionnelle', (string) $row?->explanation->base);
        // Nine years: nothing, though the cadres' own would give a month.
        self::assertSame('null', self::amount($this->leaving(ExitReason::Retirement, 'IV-3', '2017-10-01', '2400.00')));
        // Without a level nobody knows: the law's, and the line says so.
        self::assertStringContainsString('sans niveau sur la fiche du salarié, seule la légale est calculée', (string) $this->leaving(ExitReason::Retirement, null, '2006-10-01', '2400.00')?->explanation->base);
    }

    public function testACadresRetirementIsTheConventions(): void
    {
        // Twenty years: 3 500,00 × 3 = 10 500,00, the law 5 250,00. Five years: a month, the law nothing.
        $row = $this->leaving(ExitReason::Retirement, 'V-1', '2006-10-01', '3500.00');
        self::assertSame(['10500.00', 'agreement.idcc_1979.retirement_indemnity'], [self::amount($row), $row?->explanation->source?->key]);
        self::assertSame('3500.00', self::amount($this->leaving(ExitReason::Retirement, 'V-1', '2021-10-01', '3500.00')));
    }

    public function testADismissalAndAMandatoryRetirementAreTheLaws(): void
    {
        // Four years eleven months: 2 000,00 × 1/4 × 59/12 = 2 458,33.
        $row = $this->leaving(ExitReason::PersonalDismissal, 'II-2', '2021-11-01', '2000.00');
        self::assertSame(['2458.33', 'social.severance.exemption'], [self::amount($row), $row?->explanation->source?->key]);
        self::assertStringContainsString('La convention collective (IDCC 1979) renvoie à l’indemnité légale.', (string) $row?->explanation->base);
        // H14 of the case (step 9D.5): 4 years 11 months at the end of the notice, 2 371,86 × 1/4 × 59/12 = 2 915,41.
        self::assertSame('2915.41', self::amount($this->leaving(ExitReason::PersonalDismissal, 'I-3', '2021-11-01', '2371.86')));
        // Twenty years: 2 400,00 × (10/4 + 10/3) = 14 000,00.
        self::assertSame('14000.00', self::amount($this->leaving(ExitReason::MandatoryRetirement, 'III-2', '2006-10-01', '2400.00')));
        self::assertSame('14000.00', self::amount($this->leaving(ExitReason::MandatoryRetirement, 'V-1', '2006-10-01', '2400.00')));
    }

    private function leaving(ExitReason $reason, ?string $level, string $hiredOn, string $reference): ?PayslipRow
    {
        $regulatory = self::withAgreement('2026-09-30', '1979');
        $agreement = self::agreement('1979');
        $category = null === $level ? null : $agreement->getLevel($level)?->category;
        $employee = new PayslipEmployee('Salarié', 'executives' === $category, ContractType::Permanent, '151.67', Money::euros($reference), BigDecimal::of('6.0'), new \DateTimeImmutable($hiredOn), new \DateTimeImmutable('2026-09-30'), $reason, new \DateTimeImmutable('2026-06-30'));
        $payslip = PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(severance: new Severance(Money::euros($reference))), $regulatory, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), PayslipAdjustments::none(), AgreementTerms::at($agreement, $regulatory), $level, $category));

        return $payslip->row('1520') ?? $payslip->row('3100') ?? $payslip->row('3120');
    }

    private static function amount(?PayslipRow $row): string
    {
        return null === $row ? 'null' : (string) $row->employeeAmount->toDecimal();
    }
}
