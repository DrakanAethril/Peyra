<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\PayrollBody;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Payroll\Agreement\AgreementSchemes;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Plan\PayrollItemRules;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Plan\PayrollPlanFile;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The provident scheme of the branch on the payslip (step 9C.3), IDCC 1486, agreement of 27 March 1997, annex I: 0,74 % of
 * tranche 1 and 1,13 % of tranche 2, then 0,85 % and 1,10 % from 1 July 2026 (amendment no. 8 of 16 December 2025); the split
 * is the company's, the employee's part at most half; the employer's part counts towards the executives' 1,50 % of tranche 1.
 * The ceiling of 2026 is 4 005,00 a month. Expected amounts worked out by hand; 60 % for the employer, unless said otherwise.
 */
final class PayslipAgreementProvidentTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAnExecutiveAboveTheCeilingInJuneThenInJuly(): void
    {
        // 5 000,00: tranche 1 4 005,00, tranche 2 995,00.
        // June: 0,74 % → 0,296 / 0,444: 11,8548 and 17,7822; 1,13 % → 0,452 / 0,678: 4,4974 and 6,7461.
        // The minimum: 1,50 − 0,444 = 1,056 %: 42,2928.
        $june = $this->payslip('2026-06-30', '5000.00');
        self::assertSame(['4005.00', '0.296', '11.85', '0.444', '17.78'], $this->line($june, '2052'));
        self::assertSame(['995.00', '0.452', '4.50', '0.678', '6.75'], $this->line($june, '2054'));
        self::assertSame(['4005.00', null, '0.00', '1.056', '42.29'], $this->line($june, '2050'));
        // Forfait social: 17,78 + 6,75 + 42,29 + 28,00 of health = 94,82, × 8 % = 7,5856. CSG: 5 000,00 × 98,25 % + 94,82.
        self::assertSame(['94.82', null, '0.00', '8', '7.59'], $this->line($june, '2700'));
        self::assertSame('5007.32', (string) $june->row('2800')?->base);

        // July: 0,85 % → 0,34 / 0,51: 13,617 and 20,4255; 1,10 % → 0,44 / 0,66: 4,378 and 6,567. 1,50 − 0,51 = 0,99 %: 39,6495.
        $july = $this->payslip('2026-07-31', '5000.00');
        self::assertSame(['4005.00', '0.34', '13.62', '0.51', '20.43'], $this->line($july, '2052'));
        self::assertSame(['995.00', '0.44', '4.38', '0.66', '6.57'], $this->line($july, '2054'));
        self::assertSame(['4005.00', null, '0.00', '0.99', '39.65'], $this->line($july, '2050'));
        // 20,43 + 6,57 + 39,65 + 28,00 = 94,65, × 8 % = 7,572.
        self::assertSame(['94.65', null, '0.00', '8', '7.57'], $this->line($july, '2700'));

        $line = $july->row('2052')?->explanation;
        self::assertSame(['agreement.idcc_1486.provident', 'rates.tranche_1', '2026-07-01'], [$line?->source?->key, $line?->source?->path, $line?->source?->effectiveFrom->format('Y-m-d')]);
        self::assertStringContainsString('compte dans ce minimum', (string) $july->row('2050')?->explanation->rate);
    }

    public function testTheYearIsRegularisedAcrossTheChangeOfRates(): void
    {
        // January to May: 5 × 3 500,00 = 17 500,00 for 20 025,00 of ceilings, all in tranche 1. June, 8 000,00: the year 25 500,00
        // for 24 030,00: tranche 1 24 030,00 − 17 500,00 = 6 530,00, tranche 2 1 470,00.
        $june = $this->payslip('2026-06-30', '8000.00', new PayslipYearToDate(gross: Money::euros('17500.00'), ceiling: Money::euros('20025.00'), smic: Money::euros('9115.15'), charged: []));
        self::assertSame(['6530.00', '0.296', '19.33', '0.444', '28.99'], $this->line($june, '2052'));
        self::assertSame(['1470.00', '0.452', '6.64', '0.678', '9.97'], $this->line($june, '2054'));
        self::assertSame(['6530.00', null, '0.00', '1.056', '68.96'], $this->line($june, '2050'));
        self::assertSame('25500.00', (string) $june->row('2340')?->base, 'The CET on the whole year, as before (9B.10b).');

        // July, 3 500,00: the year 29 000,00 for 28 035,00: tranche 1 4 005,00, tranche 2 965,00 − 1 470,00 = − 505,00, given back at
        // the rates of July: 0,44 % 2,222 and 0,66 % 3,333.
        $july = $this->payslip('2026-07-31', '3500.00', new PayslipYearToDate(gross: Money::euros('25500.00'), ceiling: Money::euros('24030.00'), smic: Money::euros('10938.18'), charged: ['2340' => Money::euros('25500.00')->toDecimal()]));
        self::assertSame(['4005.00', '0.34', '13.62', '0.51', '20.43'], $this->line($july, '2052'));
        self::assertSame(['-505.00', '0.44', '-2.22', '0.66', '-3.33'], $this->line($july, '2054'));
        self::assertSame(['4005.00', null, '0.00', '0.99', '39.65'], $this->line($july, '2050'));
        self::assertSame('3500.00', (string) $july->row('2340')?->base);
    }

    public function testTheMinimumOfTheExecutives(): void
    {
        // The branch paid whole by the employer: 0,74 %, the 0,76 % the minimum still asks; 29,637 and 30,438.
        $whole = $this->payslip('2026-06-30', '5000.00', employer: '100');
        self::assertSame(['4005.00', null, '0.00', '0.74', '29.64'], $this->line($whole, '2052'));
        self::assertSame(['4005.00', null, '0.00', '0.76', '30.44'], $this->line($whole, '2050'));

        // Without the branch's line, the minimum whole: 60,075.
        $removed = $this->payslip('2026-06-30', '5000.00', adjustments: new PayslipAdjustments(removed: ['2052', '2054']));
        self::assertNull($removed->row('2052'));
        self::assertSame(['4005.00', null, '0.00', '1.5', '60.08'], $this->line($removed, '2050'));

        $employee = $this->payslip('2026-06-30', '2100.00', executive: false);
        self::assertNull($employee->row('2050'));
        // 2 100,00 × 0,296 % = 6,216; × 0,444 % = 9,324.
        self::assertSame(['2100.00', '0.296', '6.22', '0.444', '9.32'], $this->line($employee, '2052'));
        self::assertNull($employee->row('2054'));
    }

    public function testAnAgreementWithoutABranchSchemeOrNoneChangesNothing(): void
    {
        foreach (['3222', '0787', null] as $idcc) {
            $payslip = $this->payslip('2026-07-31', '5000.00', idcc: $idcc);
            self::assertNull($payslip->row('2052'));
            self::assertNull($payslip->row('2054'));
            self::assertSame(['4005.00', null, '0.00', '1.5', '60.08'], $this->line($payslip, '2050'), (string) $idcc);
            if (null !== $idcc) {
                self::assertSame([], AgreementSchemes::of(AgreementTerms::at(self::agreement($idcc), self::withAgreement('2026-07-31', $idcc)), $payslip->rows));
            }
        }
    }

    public function testTheControlsOfTheEmployersShares(): void
    {
        $terms = AgreementTerms::at(self::agreement('1486'), self::withAgreement('2026-07-31', '1486'));
        // The lines a validated payslip froze read the same.
        $checks = AgreementSchemes::of($terms, PayslipSnapshot::fromArray(PayslipSnapshot::toArray($this->payslip('2026-07-31', '5000.00'), PayslipYearToDate::none()))->rows);
        self::assertSame([false, false, false], array_column($checks, 'fault'));
        self::assertStringContainsString('60', $checks[0]['text']);
        self::assertStringContainsString('minimum de 1,5', $checks[1]['text']);

        // The employee bearing 60 % of the branch's: over the half the agreement allows them.
        $checks = AgreementSchemes::of($terms, $this->payslip('2026-07-31', '2100.00', executive: false, employer: '40')->rows);
        self::assertSame([true, false], array_column($checks, 'fault'));

        // Health at 74,00, 29,60 for the employer: 40 % (L911-7 of the code de la sécurité sociale asks half).
        $checks = AgreementSchemes::of($terms, $this->payslip('2026-07-31', '2100.00', executive: false, health: ['44.40', '29.60'])->rows);
        self::assertSame([false, true], array_column($checks, 'fault'));
        self::assertStringContainsString('Complémentaire santé : 40', $checks[1]['text']);
    }

    /** @param array{string, string}|null $health the employee's and the employer's, the demonstration's 28,00 each by default */
    private function payslip(string $day, string $salary, ?PayslipYearToDate $before = null, bool $executive = true, string $employer = '60', ?string $idcc = '1486', ?PayslipAdjustments $adjustments = null, ?array $health = null): Payslip
    {
        $regulatory = null === $idcc ? self::regulatoryOn($day) : self::withAgreement($day, $idcc);
        $employee = new PayslipEmployee('Salarié', $executive, ContractType::Permanent, '151.67', Money::euros($salary), BigDecimal::of('2.1'), new \DateTimeImmutable('2024-09-01'));

        return PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(), $regulatory, $this->plan($employer, $health), self::establishment('13.6'), $before ?? PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), null === $idcc ? null : AgreementTerms::at(self::agreement($idcc), $regulatory)));
    }

    /**
     * @param array{string, string}|null $health
     *
     * @return list<PayrollItemSpec>
     */
    private function plan(string $employer, ?array $health): array
    {
        $own = [];
        foreach (['2052' => 'tranche_1', '2054' => 'tranche_2'] as $code => $tranche) {
            $side = static fn (int $share): array => 0 === $share ? ['source' => 'none'] : ['source' => 'agreement', 'key' => 'provident', 'path' => $tranche, 'value' => (string) $share];
            $own[] = ['code' => (string) $code, 'label' => 'Prévoyance de branche', 'kind' => 'contribution', 'base' => 'gross', 'ceiling' => $tranche, 'employee' => $side(100 - (int) $employer), 'employer' => $side((int) $employer), 'body' => 'provident', 'line' => 'complementary_provident'];
        }
        if (null !== $health) {
            $own[] = ['code' => '2010', 'label' => 'Complémentaire santé', 'kind' => 'contribution', 'base' => 'flat', 'employee' => ['source' => 'amount', 'value' => $health[0]], 'employer' => ['source' => 'amount', 'value' => $health[1]], 'body' => 'health', 'line' => 'complementary_health'];
        }
        $body = new PayrollBody((new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor(), PayrollBodyKind::Provident, 'Institution', '');
        $specs = [];
        foreach (PayrollPlanFile::items($own, 'test') as $item) {
            $spec = PayrollItemRules::check($item['draft'], $body);
            self::assertNotNull($spec, implode(' ', $item['draft']->errors));
            $specs[$spec->code] = $spec;
        }
        foreach (self::demoPlan(true) as $spec) {
            $specs[$spec->code] ??= $spec;
        }

        return array_values($specs);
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
