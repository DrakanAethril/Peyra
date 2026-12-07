<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The last payslip of a dismissal or a retirement under IDCC 3222 (step 9A.11): the higher of the legal indemnity and
 * the agreement's (art. 50 to 52 of the text of 19 January 2017) is paid, and it is the « montant prévu par la
 * convention collective » the exemptions stand on (CGI 80 duodecies 3° b, CSS L136-1-1 III 5°) - the limits of step
 * 4.8a unchanged. Menuiserie Vasseur's plan, no level (no conventional seniority bonus). Every figure comes from
 * reference/bulletins_4_3c.py, cases 43 to 47, written from the texts and never read from the engine.
 */
final class PayslipAgreementSeveranceTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** Case 43: 15 years - the law's 10 833,33 against the agreement's 9 533,33. */
    public function testAtFifteenYearsTheLegalIndemnityIsPaid(): void
    {
        $payslip = $this->dismissal('2011-10-01');

        $row = $payslip->row('3100');
        self::assertSame('10833.33', $this->amount($row?->employeeAmount));
        self::assertNull($payslip->row('2830'));
        self::assertStringContainsString('Indemnité légale :', (string) $row?->explanation->formula);
        self::assertStringContainsString('Indemnité conventionnelle de licenciement (IDCC 3222)', (string) $row?->explanation->base);
        self::assertStringContainsString('La plus forte est versée : la légale', (string) $row?->explanation->base);
        self::assertSame('social.severance.exemption', $row?->explanation->source?->key);
        self::assertSame(['572.56', '744.46', '2027.44', '2130.33', '127.82', '12732.95', '3344.46'], $this->figures($payslip));
    }

    /** Case 44: 25 years - the agreement's 20 366,67 against 19 500,00, exempt whole: it is the floor of the exemptions. */
    public function testAtTwentyFiveYearsTheConventionalIndemnityIsPaidAndExemptWhole(): void
    {
        $payslip = $this->dismissal('2001-10-01');

        $row = $payslip->row('3100');
        self::assertSame('20366.67', $this->amount($row?->employeeAmount));
        // Without the agreement as floor, 866,67 would bear the CSG and the previous year's gross pay would be asked.
        self::assertNull($payslip->row('1510'));
        self::assertNull($payslip->row('2830'));
        self::assertStringContainsString('Indemnité conventionnelle :', (string) $row?->explanation->formula);
        self::assertStringContainsString('la conventionnelle (20', (string) $row?->explanation->base);
        self::assertSame('agreement.idcc_3222.dismissal_indemnity', $row?->explanation->source?->key);
        self::assertContains('Impôt sur le revenu : le montant conventionnel est exonéré en totalité.', $row->explanation->notes);
        self::assertSame(['572.56', '744.46', '2027.44', '2130.33', '127.82', '22266.29', '3344.46'], $this->figures($payslip));
    }

    /** Case 45: 35 years - 12,83 months capped at 12, 31 200,00, against the law's 28 166,67. */
    public function testTheCapOfTwelveMonths(): void
    {
        $payslip = $this->dismissal('1991-10-01');

        self::assertSame('31200.00', $this->amount($payslip->row('3100')?->employeeAmount));
        self::assertStringContainsString('plafonnés à 12 mois', (string) $payslip->row('3100')?->explanation->base);
        self::assertSame(['572.56', '744.46', '2027.44', '2130.33', '127.82', '33099.62', '3344.46'], $this->figures($payslip));
    }

    /** Case 46: a voluntary retirement at 20 years - 2,5 months (7 000,00) against the law's 1,5, subject whole. */
    public function testAVoluntaryRetirementAtTwentyYears(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2800.00'), BigDecimal::of('3.5'), new \DateTimeImmutable('2006-07-01'), new \DateTimeImmutable('2026-06-30'), ExitReason::Retirement, new \DateTimeImmutable('2026-04-30'));
        $payslip = $this->payslip('2026-06-30', $employee, new Severance(Money::euros('2800.00')));

        $row = $payslip->row('1520');
        self::assertSame('7000.00', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('Indemnité légale de départ à la retraite : 2', (string) $row?->explanation->base);
        self::assertStringContainsString('Indemnité conventionnelle de départ à la retraite (IDCC 3222)', (string) $row?->explanation->base);
        self::assertSame('agreement.idcc_3222.retirement_indemnity', $row?->explanation->source?->key);
        self::assertSame(['2779', '6.8', '188.97'], $this->line($payslip, '2800'));
        self::assertSame(['7000', '6.8', '476.00'], $this->line($payslip, '2830'));
        self::assertSame(['2029.72', '4249.14', '7770.28', '8081.88', '282.87', '7487.41', '14049.14'], $this->figures($payslip));
    }

    /** Case 47: a mise à la retraite (art. 52: the legal dismissal indemnity) - case 28's payslip, unchanged. */
    public function testAMandatoryRetirementIsTheLegalIndemnity(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('3200.00'), BigDecimal::of('5.3'), new \DateTimeImmutable('1996-01-01'), new \DateTimeImmutable('2026-09-30'), ExitReason::MandatoryRetirement, new \DateTimeImmutable('2026-07-31'));
        $payslip = $this->payslip('2026-09-30', $employee, new Severance(Money::euros('3200.00')));

        $row = $payslip->row('3120');
        self::assertSame('30133.33', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('Indemnité conventionnelle de mise à la retraite (IDCC 3222) : l’indemnité légale de licenciement', (string) $row?->explanation->base);
        self::assertSame('12053.33', $this->amount($payslip->row('2710')?->employerAmount));
        self::assertSame(['697.61', '13193.52', '2502.39', '2622.38', '138.99', '32496.73', '16393.52'], $this->figures($payslip));
    }

    /** A conventional termination agreed under the conventional dismissal indemnity is refused (ANI of 11 January 2008, avenant 4). */
    public function testAConventionalTerminationAgreedBelowTheAgreementsIndemnityIsRefused(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2600.00'), BigDecimal::of('6.0'), new \DateTimeImmutable('2001-10-01'), new \DateTimeImmutable('2026-09-30'), ExitReason::ConventionalTermination, new \DateTimeImmutable('2026-07-15'));

        $this->expectExceptionMessage('ne peut être inférieure à l’indemnité conventionnelle de licenciement');
        $this->payslip('2026-09-30', $employee, new Severance(Money::euros('2600.00'), Money::euros('20000.00'), Money::euros('31200.00')));
    }

    private function dismissal(string $hiredOn): Payslip
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2600.00'), BigDecimal::of('6.0'), new \DateTimeImmutable($hiredOn), new \DateTimeImmutable('2026-09-30'), ExitReason::PersonalDismissal, new \DateTimeImmutable('2026-07-15'));

        return $this->payslip('2026-09-30', $employee, new Severance(Money::euros('2600.00')));
    }

    private function payslip(string $day, PayslipEmployee $employee, Severance $severance): Payslip
    {
        $snapshot = self::withAgreement($day);

        return PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(severance: $severance), $snapshot, self::demoPlan(), self::establishment(), PayslipYearToDate::none(), PayslipAdjustments::none(), AgreementTerms::at(self::agreement(), $snapshot)));
    }

    /** @return list<string> employee and employer contributions, net social, net taxable, tax, net paid, employer's cost */
    private function figures(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    /** @return list<?string> base, rate, amount */
    private function line(Payslip $payslip, string $code): array
    {
        $row = $payslip->row($code);

        return [null === $row?->base ? null : (string) $row->base->strippedOfTrailingZeros(), null === $row?->employeeRate ? null : (string) $row->employeeRate->strippedOfTrailingZeros(), $this->amount($row?->employeeAmount)];
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
