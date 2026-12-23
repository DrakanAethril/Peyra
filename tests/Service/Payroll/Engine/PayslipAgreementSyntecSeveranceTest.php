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
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The indemnities of the end of a contract under IDCC 1486 (step 9C.2), in the wording in force since 1 May 2023: art. 4.5
 * (dismissal: one rate for every year, given by the whole seniority; the twelfth of the twelve months before the
 * notification) and 4.8 (voluntary departure, mise à la retraite). The law's (R1234-2: a quarter of a month up to ten years, a
 * third beyond) is the floor in euros. Every contract ends on 30/09/2026; amounts worked out by hand.
 */
final class PayslipAgreementSyntecSeveranceTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAnExecutiveOfSevenYearsHasAThirdForEveryYear(): void
    {
        // 84 months: 4 200,00 × 1/3 × 7 = 9 800,00; the law 4 200,00 × 1/4 × 7 = 7 350,00.
        $payslip = $this->leaving(ExitReason::PersonalDismissal, 'IC2.3', '2019-10-01', '2026-06-30', new Severance(Money::euros('4200.00')));

        $row = $payslip->row('3100');
        self::assertSame('9800.00', $this->amount($row?->employeeAmount));
        self::assertSame('agreement.idcc_1486.dismissal_indemnity', $row?->explanation->source?->key);
        self::assertStringContainsString('1/4 sous 2 ans d’ancienneté, 1/3 à partir de 2 ans, toutes les années comptées', $row->explanation->base);
        self::assertStringContainsString('le salaire de référence conventionnel n’étant pas saisi', $row->explanation->base);
        self::assertNull($payslip->row('1510'));
        self::assertNull($payslip->row('2830'), 'Exempt whole: the agreement’s amount is the floor of the exemptions.');
    }

    public function testAnExecutiveUnderTwoYearsHasAQuarter(): void
    {
        // 18 months: 3 600,00 × 1/4 × 18/12 = 1 350,00 on both sides, the law's on a tie.
        $row = $this->leaving(ExitReason::PersonalDismissal, 'IC1.2', '2025-04-01', '2026-06-30', new Severance(Money::euros('3600.00')))->row('3100');
        self::assertSame(['1350.00', 'social.severance.exemption'], [$this->amount($row?->employeeAmount), $row?->explanation->source?->key]);

        // 22 months at the notification, 25 at the end of the notice, which the amount counts: 3 600,00 × 1/3 × 25/12 = 2 500,00.
        $row = $this->leaving(ExitReason::PersonalDismissal, 'IC1.2', '2024-09-01', '2026-07-01', new Severance(Money::euros('3600.00')))->row('3100');
        self::assertSame('2500.00', $this->amount($row?->employeeAmount));

        // Seven months at the notification: no right, whatever the notice adds.
        self::assertNull($this->leaving(ExitReason::PersonalDismissal, 'IC1.2', '2025-12-01', '2026-07-01', new Severance(Money::euros('3600.00')))->row('3100'));
    }

    /** Art. 4.5 read alike for both categories: « après 10 ans d'ancienneté : 1/3 de mois pour chaque année de présence ». */
    public function testAnEtamHasAThirdForEveryYearFromTenYears(): void
    {
        $dismissal = fn (string $hiredOn): string => $this->amount($this->leaving(ExitReason::EconomicDismissal, 'E3.1', $hiredOn, '2026-07-31', new Severance(Money::euros('3000.00')))->row('3100')?->employeeAmount);

        // Nine years: 3 000,00 × 1/4 × 9 = 6 750,00, the law's too.
        self::assertSame('6750.00', $dismissal('2017-10-01'));
        // Twelve years: 3 000,00 × 1/3 × 12 = 12 000,00; the law 3 000,00 × (10/4 + 2/3) = 9 500,00.
        self::assertSame('12000.00', $dismissal('2014-10-01'));
    }

    public function testTheLawIsAFloorInEuros(): void
    {
        // Four years. The agreement: 3 000,00 (twelve months, without the overtime's increases) × 4/3 = 4 000,00. The law, on the
        // better average of three months: 4 800,00 × 4/4 = 4 800,00.
        $row = $this->leaving(ExitReason::PersonalDismissal, 'IC2.2', '2022-10-01', '2026-06-30', new Severance(Money::euros('4800.00'), conventionalReference: Money::euros('3000.00')))->row('3100');
        self::assertSame('4800.00', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('salaire de référence conventionnel : le douzième des douze mois', (string) $row?->explanation->base);
        self::assertStringContainsString('La plus forte est versée : la légale', (string) $row?->explanation->base);

        // On 3 900,00, the agreement's 5 200,00 is the higher.
        $row = $this->leaving(ExitReason::PersonalDismissal, 'IC2.2', '2022-10-01', '2026-06-30', new Severance(Money::euros('4800.00'), conventionalReference: Money::euros('3900.00')))->row('3100');
        self::assertSame('5200.00', $this->amount($row?->employeeAmount));
    }

    public function testWithoutALevelTheLawsIsPaidAndTheLineSaysSo(): void
    {
        $row = $this->leaving(ExitReason::PersonalDismissal, null, '2019-10-01', '2026-06-30', new Severance(Money::euros('4200.00')))->row('3100');

        self::assertSame('7350.00', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('sans niveau sur la fiche du salarié', (string) $row?->explanation->base);
    }

    public function testAMandatoryRetirementIsAtLeastTheConventionalDismissalIndemnity(): void
    {
        // Thirty years: 5 000,00 × 1/3 × 30 = 50 000,00; the law 5 000,00 × (10/4 + 20/3) = 45 833,33.
        $payslip = $this->leaving(ExitReason::MandatoryRetirement, 'IC3.1', '1996-10-01', '2026-06-30', new Severance(Money::euros('5000.00')));

        $row = $payslip->row('3120');
        self::assertSame('50000.00', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('au moins l’indemnité conventionnelle de licenciement', (string) $row?->explanation->base);
        self::assertNull($payslip->row('2830'));
        // The employer's specific contribution, 40 % of the part exempt: 20 000,00.
        self::assertSame('20000.00', $this->amount($payslip->row('2710')?->employerAmount));
    }

    public function testAConventionalTerminationAgreedBelowTheAgreementsIsRefused(): void
    {
        $this->expectExceptionMessage('ne peut être inférieure à l’indemnité conventionnelle de licenciement');
        $this->leaving(ExitReason::ConventionalTermination, 'IC2.3', '2019-10-01', '2026-06-30', new Severance(Money::euros('4200.00'), Money::euros('9000.00'), Money::euros('50400.00')));
    }

    public function testAResignationPaysNoIndemnity(): void
    {
        $payslip = $this->leaving(ExitReason::Resignation, 'IC2.3', '2019-03-04', '2026-06-30', null);
        foreach (['1510', '1520', '3100', '3110', '3120'] as $code) {
            self::assertNull($payslip->row($code));
        }
    }

    /** Art. 4.8: a month at five years, a fifth more for each year from the sixth, on the same twelve months. */
    public function testAVoluntaryDeparture(): void
    {
        $line = function (string $hiredOn, Severance $severance): array {
            $row = $this->leaving(ExitReason::Retirement, 'IC2.3', $hiredOn, '2026-07-31', $severance)->row('1520');

            return [(string) $row?->base, (string) $row?->employeeRate?->strippedOfTrailingZeros(), $this->amount($row?->employeeAmount)];
        };
        $plain = new Severance(Money::euros('3800.00'));

        self::assertSame(['', '', 'null'], $line('2021-11-01', $plain), 'Four complete years: neither the agreement’s nor the law’s.');
        self::assertSame(['3800.00', '1', '3800.00'], $line('2021-10-01', $plain));
        // Six years: 3 800,00 × 1,2 = 4 560,00.
        self::assertSame(['3800.00', '1.2', '4560.00'], $line('2020-10-01', $plain));
        // Twenty-five years: 1 + 20 × 1/5 = 5 months, against the law's month and a half.
        self::assertSame(['3800.00', '5', '19000.00'], $line('2001-10-01', $plain));
        // On its own reference: 3 500,00 × 5.
        self::assertSame(['3500.00', '5', '17500.00'], $line('2001-10-01', new Severance(Money::euros('3800.00'), conventionalReference: Money::euros('3500.00'))));
    }

    /** What is forced on the line is what its CSG and the net taxable stand on, as under 787 (review 9B.R1). */
    public function testTheCsgAndTheNetTaxableFollowTheLineForced(): void
    {
        $with = fn (PayslipAdjustments $adjustments): Payslip => $this->leaving(ExitReason::Retirement, 'IC2.3', '2001-10-01', '2026-07-31', new Severance(Money::euros('3800.00')), $adjustments);
        $calculated = $with(PayslipAdjustments::none());
        self::assertSame(['19000', '1292.00'], [(string) $calculated->row('2830')?->base?->strippedOfTrailingZeros(), $this->amount($calculated->row('2830')?->employeeAmount)]);

        // The rate forced to 4 months: 15 200,00, and 15 200,00 × 6,8 % = 1 033,60.
        $forced = $with(new PayslipAdjustments(forced: ['1520' => new PayslipForcing(employeeRate: BigDecimal::of('4'))]));
        self::assertSame('15200.00', $this->amount($forced->row('1520')?->employeeAmount));
        self::assertSame(['15200', '1033.60'], [(string) $forced->row('2830')?->base?->strippedOfTrailingZeros(), $this->amount($forced->row('2830')?->employeeAmount)]);
        self::assertStringContainsString("part imposable 15\u{202F}200,00", $forced->totals->explanations['netTaxable']->base);
        self::assertTrue($forced->totals->netTaxable->compareTo($calculated->totals->netTaxable) < 0);
    }

    private function leaving(ExitReason $reason, ?string $level, string $hiredOn, string $notifiedOn, ?Severance $severance, ?PayslipAdjustments $adjustments = null): Payslip
    {
        $regulatory = self::withAgreement('2026-09-30', '1486');
        $agreement = self::agreement('1486');
        $category = null === $level ? null : $agreement->getLevel($level)?->category;
        $employee = new PayslipEmployee('Salarié', 'executives' === $category, ContractType::Permanent, '151.67', Money::euros('4200.00'), BigDecimal::of('6.0'), new \DateTimeImmutable($hiredOn), new \DateTimeImmutable('2026-09-30'), $reason, new \DateTimeImmutable($notifiedOn));

        return PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(severance: $severance), $regulatory, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), AgreementTerms::at($agreement, $regulatory), $level, $category));
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
