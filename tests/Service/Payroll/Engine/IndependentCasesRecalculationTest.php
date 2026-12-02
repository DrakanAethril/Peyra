<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The independent check of the complementary cases (step 4.9): a last payslip for each case of step 4.8, in 2025
 * and in 2026, recalculated by a script written for the review that reads neither the engine nor the earlier
 * reference scripts - `reference/revue_4_9.py`, from the rules read again on the official sources. The figures
 * below are what that script prints; the engine must give them to the cent.
 */
final class IndependentCasesRecalculationTest extends TestCase
{
    use StandardPlanFixture;

    /**
     * The payslip's day, the employee, the month's elements, then what the script prints: the gross lines by code,
     * the gross pay, the general reduction, the indemnity paid outside the gross pay, the CSG base of the indemnity,
     * the employer's contribution of L137-12, and the totals (employee and employer contributions, net social, net
     * taxable, tax, net paid, employer's cost).
     */
    public static function cases(): iterable
    {
        yield 'Deux tiers 2026' => ['2026-10-31', self::employee('2400.00', '4.1', '2010-05-03'),
            new PayslipVariables(quantities: ['1210' => BigDecimal::of('120'), '1220' => BigDecimal::of('40'), '1225' => BigDecimal::of('80')], amounts: ['1220' => Money::euros('160.00'), '1225' => Money::euros('300.00')]),
            ['1000' => '2400.00', '1210' => '-1898.86', '1220' => '409.66', '1225' => '543.94'], '1454.74', '280.62', null, null, null,
            ['333.89', '371.69', '1120.85', '1191.11', '48.84', '1072.01', '1826.43']];
        yield 'Deux tiers 2025' => ['2025-03-31', self::employee('1900.00', '0', '2012-01-09'),
            new PayslipVariables(quantities: ['1210' => BigDecimal::of('151.67'), '1220' => BigDecimal::of('30'), '1225' => BigDecimal::of('121.67')], amounts: ['1220' => Money::euros('400.00'), '1225' => Money::euros('600.00')]),
            ['1000' => '1900.00', '1210' => '-1900.00', '1220' => '0.00', '1225' => '416.13'], '416.13', '114.60', null, null, null,
            ['117.43', '59.38', '298.70', '339.36', '0.00', '298.70', '475.51']];

        yield 'Préavis payé 2026' => ['2026-10-31', self::employee('3100.00', '6.2', '2018-02-12', true, '2026-10-11', ExitReason::PersonalDismissal, '2026-08-10', waived: '2026-09-15'),
            new PayslipVariables(compensatoryLeave: new PaidLeave('70', '10', '25', Money::euros('30000.00')), severance: new Severance(Money::euros('3100.00'))),
            ['1000' => '3100.00', '1230' => '-2000.00', '1240' => '-1100.00', '1340' => '1100.00', '1320' => '1430.74'], '2530.74', null, ['3100', '6716.67'], null, null,
            ['551.14', '1140.64', '1979.60', '2081.14', '129.03', '8567.24', '3671.38']];
        yield 'Préavis payé 2025' => ['2025-04-30', self::employee('2300.00', '2.5', '2021-06-01', false, '2025-04-04', ExitReason::PersonalDismissal, '2025-02-03', waived: '2025-03-10'),
            new PayslipVariables(compensatoryLeave: new PaidLeave('84', '12', '25', Money::euros('27000.00')), severance: new Severance(Money::euros('2300.00'))),
            ['1000' => '2300.00', '1230' => '-1993.33', '1240' => '-306.67', '1340' => '306.67', '1320' => '1310.72'], '1617.39', null, ['3100', '2204.17'], null, null,
            ['357.03', '723.87', '1260.36', '1335.26', '33.38', '3431.15', '2341.26']];

        // The ground excludes the notice and the indemnity, whatever else the fiche and the elements say.
        yield 'Faute lourde 2026' => ['2026-02-28', self::employee('2650.00', '3.0', '2019-09-02', false, '2026-02-13', ExitReason::PersonalDismissal, '2026-02-13', ground: ExitGround::GrossMisconduct, waived: '2026-02-01'),
            new PayslipVariables(compensatoryLeave: new PaidLeave('98', '14', '30', Money::euros('31500.00')), severance: new Severance(Money::euros('2650.00'))),
            ['1000' => '2650.00', '1230' => '-1419.64', '1320' => '1712.27'], '2942.63', null, null, null, null,
            ['635.20', '1296.08', '2307.43', '2420.09', '72.60', '2234.83', '4238.71']];
        yield 'Faute grave 2025' => ['2025-07-31', self::employee('2050.00', '0', '2016-11-14', false, '2025-07-18', ExitReason::PersonalDismissal, '2025-07-18', ground: ExitGround::SeriousMisconduct),
            new PayslipVariables(compensatoryLeave: new PaidLeave('49', '7', '25', Money::euros('24000.00')), severance: new Severance(Money::euros('2050.00'))),
            ['1000' => '2050.00', '1230' => '-859.68', '1320' => '705.33'], '1895.65', null, null, null, null,
            ['425.76', '691.98', '1469.89', '1552.71', '0.00', '1469.89', '2587.63']];

        yield 'Huit mois 2026' => ['2026-07-31', self::employee('2200.00', '1.3', '2025-10-06', false, '2026-07-07', ExitReason::PersonalDismissal, '2026-06-08'),
            new PayslipVariables(compensatoryLeave: new PaidLeave('70', '10', '22.5', Money::euros('19800.00')), severance: new Severance(Money::euros('2200.00'))),
            ['1000' => '2200.00', '1230' => '-1703.22', '1320' => '1015.36'], '1512.14', null, ['3100', '412.50'], null, null,
            ['340.74', '679.60', '1171.40', '1243.30', '16.16', '1567.74', '2191.74']];
        yield 'Huit mois 2025' => ['2025-02-28', self::employee('1850.00', '0', '2024-05-19', false, '2025-02-19', ExitReason::PersonalDismissal, '2025-01-20'),
            new PayslipVariables(compensatoryLeave: new PaidLeave('56', '8', '22', Money::euros('16650.00')), severance: new Severance(Money::euros('1850.00'))),
            ['1000' => '1850.00', '1230' => '-594.64', '1320' => '683.06'], '1938.42', '9.50', ['3100', '346.88'], null, null,
            ['434.68', '698.44', '1503.74', '1587.78', '0.00', '1850.62', '2636.86']];

        yield 'Part soumise 2026, licenciement au-delà de 2 PASS' => ['2026-04-30', self::employee('11500.00', '14', '1994-03-01', true, '2026-04-30', ExitReason::PersonalDismissal, '2026-02-02'),
            new PayslipVariables(severance: new Severance(Money::euros('11500.00'))),
            ['1000' => '11500.00', '1510' => '17602.22'], '29102.22', null, ['3100', '96120.00'], '17602.22', null,
            ['5877.31', '12065.91', '23224.91', '7688.31', '1076.36', '118268.55', '41168.13']];
        yield 'Part soumise 2025, rupture au-delà de 10 PASS' => ['2025-10-31', self::employee('9000.00', '20', '2003-01-06', true, '2025-10-31', ExitReason::ConventionalTermination, '2025-06-16'),
            new PayslipVariables(severance: new Severance(Money::euros('9500.00'), Money::euros('500000.00'), Money::euros('110000.00'))),
            ['1000' => '9000.00', '1510' => '500000.00'], '509000.00', null, null, '500000.00', null,
            ['54576.69', '127136.68', '454423.31', '236210.27', '47242.05', '407181.26', '636136.68']];

        yield 'Rupture, droit à pension 2026' => ['2026-05-31', self::employee('2900.00', '4.5', '1999-04-01', false, '2026-05-31', ExitReason::ConventionalTermination, '2026-03-02', pension: true),
            new PayslipVariables(severance: new Severance(Money::euros('3050.00'), Money::euros('30000.00'), Money::euros('34800.00'))),
            ['1000' => '2900.00'], '2900.00', '321.61', ['3110', '30000.00'], '4922.22', '12000.00',
            ['1112.53', '12950.95', '1787.47', '32041.65', '1441.87', '30345.60', '15850.95']];
        yield 'Rupture, droit à pension 2025' => ['2025-11-30', self::employee('3400.00', '8', '2008-09-15', true, '2025-11-30', ExitReason::ConventionalTermination, '2025-03-02', pension: true),
            new PayslipVariables(severance: new Severance(Money::euros('3500.00'), Money::euros('60000.00'), Money::euros('42000.00'))),
            ['1000' => '3400.00'], '3400.00', null, ['3110', '60000.00'], '42888.89', '18000.00',
            ['4905.27', '19271.10', '-1505.27', '59865.67', '4789.25', '53705.48', '22671.10']];

        yield 'Départ à la retraite 2026' => ['2026-03-31', self::employee('3300.00', '5', '1994-09-05', false, '2026-03-31', ExitReason::Retirement, '2026-01-15'),
            new PayslipVariables(severance: new Severance(Money::euros('3300.00'))),
            ['1000' => '3300.00', '1520' => '6600.00'], '9900.00', null, null, '6600.00', null,
            ['2048.83', '4292.17', '7851.17', '8165.41', '408.27', '7442.90', '14192.17']];
        yield 'Départ à la retraite 2025' => ['2025-08-31', self::employee('2400.00', '1.8', '2012-02-01', false, '2025-08-15', ExitReason::Retirement, '2025-06-13'),
            new PayslipVariables(severance: new Severance(Money::euros('2450.00'))),
            ['1000' => '2400.00', '1230' => '-1238.71', '1520' => '1225.00'], '2386.29', null, null, '1225.00', null,
            ['527.65', '1011.57', '1858.64', '1956.07', '35.21', '1823.43', '3397.86']];

        yield 'Mise à la retraite 2026' => ['2026-07-31', self::employee('3600.00', '3.6', '1990-06-11', false, '2026-07-03', ExitReason::MandatoryRetirement, '2026-05-04'),
            new PayslipVariables(severance: new Severance(Money::euros('3600.00'))),
            ['1000' => '3600.00', '1230' => '-3251.61'], '348.39', '19.41', ['3120', '40200.00'], null, '16080.00',
            ['103.32', '16238.12', '245.07', '283.81', '10.22', '40434.85', '16586.51']];
        yield 'Mise à la retraite 2025, au-delà de 2 PASS' => ['2025-03-31', self::employee('6200.00', '11', '1985-01-07', true, '2025-03-31', ExitReason::MandatoryRetirement, '2025-01-31'),
            new PayslipVariables(severance: new Severance(Money::euros('6400.00'), Money::euros('260000.00'), Money::euros('80000.00'))),
            ['1000' => '6200.00', '1510' => '165800.00'], '172000.00', null, ['3120', '94200.00'], '179644.44', '28260.00',
            ['21887.34', '74807.61', '150112.66', '95145.34', '10465.99', '233846.67', '246807.61']];

        yield 'CDD rompu 2026' => ['2026-04-30', self::employee('2050.00', '1.3', '2026-01-05', false, '2026-04-17', ExitReason::EarlyTermination, '2026-04-10', ground: ExitGround::EmployerInitiative, term: '2026-07-31'),
            new PayslipVariables(amounts: ['1500' => Money::euros('7790.00')], compensatoryLeave: new PaidLeave('35', '5', '9', Money::euros('7790.00'))),
            ['1000' => '2050.00', '1230' => '-888.33', '1500' => '895.17', '1320' => '547.05', '1530' => '7038.33'], '9642.22', null, null, '7038.33', null,
            ['1977.90', '4155.71', '7664.32', '7971.43', '103.63', '7560.69', '13797.93']];
        yield 'CDD rompu 2025' => ['2025-09-30', self::employee('1950.00', '0', '2025-06-02', false, '2025-09-30', ExitReason::EarlyTermination, '2025-09-23', ground: ExitGround::EmployerInitiative, term: '2025-12-19'),
            new PayslipVariables(amounts: ['1500' => Money::euros('7735.00')], compensatoryLeave: new PaidLeave('42', '6', '10', Money::euros('7735.00'))),
            ['1000' => '1950.00', '1500' => '968.50', '1320' => '639.21', '1530' => '5095.16'], '8652.87', null, null, '5095.16', null,
            ['1798.50', '3747.59', '6854.37', '7132.31', '0.00', '6854.37', '12400.46']];

    }

    /**
     * @param array<string, string>      $lines
     * @param array{0: string, 1: string}|null $outside
     * @param list<string>               $totals
     */
    #[DataProvider('cases')]
    public function testTheEngineMeetsTheReviewScript(string $day, PayslipEmployee $employee, PayslipVariables $variables, array $lines, string $gross, ?string $reduction, ?array $outside, ?string $severanceCsg, ?string $employerContribution, array $totals): void
    {
        $payslip = PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn($day), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));

        $grossLines = [];
        foreach ($payslip->rows as $row) {
            if (\in_array($row->code, ['1000', '1210', '1220', '1225', '1230', '1240', '1340', '1320', '1500', '1510', '1520', '1530'], true)) {
                $grossLines[$row->code] = self::amount($row->employeeAmount);
            }
        }
        ksort($grossLines);
        ksort($lines);
        self::assertSame($lines, $grossLines, 'Lignes de brut');
        self::assertSame($gross, self::amount($payslip->gross), 'Brut');
        $made = $payslip->generalReduction?->amount;
        self::assertSame($reduction ?? '0.00', self::amount(null === $made || $made->isZero() ? null : $made), 'Réduction générale');
        foreach (['3100', '3110', '3120'] as $code) {
            self::assertSame($outside !== null && $outside[0] === $code ? $outside[1] : null, null === $payslip->row($code) ? null : self::amount($payslip->row($code)->employeeAmount), 'Hors du brut, '.$code);
        }
        self::assertSame($severanceCsg, null === ($base = $payslip->row('2830')?->base) ? null : (string) $base->toScale(2), 'Assiette CSG de l’indemnité');
        self::assertSame($employerContribution, null === ($row = $payslip->row('2710')) ? null : self::amount($row->employerAmount), 'Contribution patronale L137-12');
        $t = $payslip->totals;
        self::assertSame($totals, array_map(self::amount(...), [$t->employeeContributions, $t->employerContributions, $t->netSocial, $t->netTaxable, $t->withholdingTax, $t->netPay, $t->employerCost]), 'Totaux');
    }

    /** Case 4, the other side: seven months and 29 days at the letter, nine months at the notice's end - no indemnity. */
    public function testSevenMonthsAtTheLetterPayNothing(): void
    {
        foreach ([['2026-07-31', '2025-10-06', '2026-07-07', '2026-06-05'], ['2025-02-28', '2024-05-19', '2025-02-19', '2025-01-17']] as [$day, $hired, $last, $notified]) {
            $employee = self::employee('2000.00', '0', $hired, false, $last, ExitReason::PersonalDismissal, $notified);
            $payslip = PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(severance: new Severance(Money::euros('2000.00'))), self::regulatoryOn($day), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));
            self::assertNull($payslip->row('3100'), $notified);
        }
    }

    private static function employee(string $salary, string $tax, string $hired, bool $executive = false, ?string $last = null, ?ExitReason $reason = null, ?string $notified = null, ?ExitGround $ground = null, ?string $waived = null, bool $pension = false, ?string $term = null): PayslipEmployee
    {
        $date = static fn (?string $day): ?\DateTimeImmutable => null === $day ? null : new \DateTimeImmutable($day);

        return new PayslipEmployee('Salarié', $executive, null === $term ? ContractType::Permanent : ContractType::FixedTerm, '151.67', Money::euros($salary), BigDecimal::of($tax), new \DateTimeImmutable($hired), $date($last), $reason, $date($notified), $date($term), $ground, $date($waived), $pension);
    }

    private static function amount(?Money $money): string
    {
        return (string) ($money ?? Money::zero())->toDecimal();
    }
}
