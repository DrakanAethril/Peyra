<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\SickPayOrigin;
use App\Service\Payroll\Agreement\AgreementMinimum;
use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Payroll\Payslip\PayslipControls;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The independent check of the payslips under IDCC 3222 (step 9A.16): fifteen payslips recalculated by a script
 * written for the check, which reads neither the engine, nor config/, nor the earlier reference scripts -
 * `reference/revue_conventions.py`, from the agreement's texts read again on Légifrance on 08/12/2026. The figures
 * below are what that script prints; the engine must give them to the cent. Each payslip is taken alone (first of
 * the year to date) in Menuiserie Vasseur's plan with the conventional rubriques.
 */
final class IndependentAgreementRecalculationTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /**
     * The payslip's day, the employee, the month's elements, the level and its category, then what the script prints:
     * the gross lines by code, the gross pay, the general reduction, the indemnity paid outside the gross pay, and the
     * totals (employee and employer contributions, net social, net taxable, tax, net paid, employer's cost).
     */
    public static function cases(): iterable
    {
        $paidLeave = static fn (string $hours, string $days): PaidLeave => new PaidLeave($hours, $days, '30', Money::euros('31124.35'));
        $bonnet = self::employee('2350.00', '4.1', '2010-01-04');
        yield 'Claire Bonnet, août 2026 (horaire moyen)' => ['2026-08-31', $bonnet, new PayslipVariables(rates: ['1010' => BigDecimal::of('10')], paidLeave: $paidLeave('105', '17')), 'TAM-N5E3', 'supervisors',
            ['1000' => '2350.00', '1010' => '235.00', '1015' => '20.87', '1300' => '-1626.89', '1310' => '1763.71', '1350' => '352.74'], '3095.43', '280.45', null,
            ['675.81', '1075.99', '2419.62', '2536.63', '104.00', '2315.62', '4171.42']];
        yield 'Claire Bonnet, décembre 2026 (horaire réel)' => ['2026-12-31', $bonnet, new PayslipVariables(rates: ['1010' => BigDecimal::of('10')], paidLeave: $paidLeave('35', '6'), absenceMethod: AbsenceMethod::RealHours), 'TAM-N5E3', 'supervisors',
            ['1000' => '2350.00', '1010' => '235.00', '1015' => '20.87', '1300' => '-510.87', '1310' => '622.49', '1350' => '124.50'], '2841.99', '335.35', null,
            ['623.00', '912.31', '2218.99', '2328.78', '95.48', '2123.51', '3754.30']];

        yield 'Kevin Brun, septembre 2026 (minimum)' => ['2026-09-30', self::employee('1872.00', '0', '2024-03-04'), new PayslipVariables(), 'N2E2', 'workers',
            ['1000' => '1872.00'], '1872.00', '697.32', null,
            ['420.85', '134.08', '1451.15', '1533.30', '0.00', '1451.15', '2006.08']];

        $fournier = self::employee('1868.00', '0.5', '2021-10-11');
        yield 'Damien Fournier, octobre 2026 (horaire moyen)' => ['2026-10-31', $fournier, self::sick('1010', '4', '56', ['1221' => '35'], '214.90', '2026-10-12'), 'N1', 'workers',
            ['1000' => '1868.00', '1010' => '74.72', '1210' => '-689.71', '1221' => '216.17'], '1469.18', '481.89', null,
            ['336.90', '176.62', '1132.28', '1202.96', '6.01', '1126.27', '1645.80']];
        yield 'Damien Fournier, octobre 2026 (horaire réel)' => ['2026-10-31', $fournier, self::sick('1010', '4', '56', ['1221' => '35'], '214.90', '2026-10-12', AbsenceMethod::RealHours), 'N1', 'workers',
            ['1000' => '1868.00', '1010' => '74.72', '1210' => '-679.27', '1221' => '209.65'], '1473.10', '483.32', null,
            ['337.71', '176.87', '1135.39', '1206.18', '6.03', '1129.36', '1649.97']];

        yield 'Thomas Lefèvre, 14 juillet travaillé' => ['2026-07-31', self::employee('2400.00', '3.5', '2022-12-01'), new PayslipVariables(quantities: ['1150' => BigDecimal::of('7')], rates: ['1010' => BigDecimal::of('3')]), 'N3E2', 'workers',
            ['1000' => '2400.00', '1010' => '72.00', '1150' => '110.77'], '2582.77', '404.20', null,
            ['568.97', '732.24', '2013.80', '2116.20', '74.07', '1939.73', '3315.01']];

        yield 'Élodie Masson, entrée le 15/06/2026' => ['2026-06-30', self::employee('2500.00', '3.8', '2026-06-15'), new PayslipVariables(), 'TAM-N6E1', 'supervisors',
            ['1000' => '2500.00', '1230' => '-1166.67'], '1333.33', '229.20', null,
            ['308.58', '370.99', '1024.75', '1091.55', '41.48', '983.27', '1704.32']];

        yield 'Licenciement à 25 ans' => ['2026-03-31', self::employee('2400.00', '2.9', '2001-04-01', '2026-03-31', ExitReason::PersonalDismissal, '2026-01-30'),
            new PayslipVariables(rates: ['1010' => BigDecimal::of('10')], severance: new Severance(Money::euros('2640.00'))), 'N4E2', 'workers',
            ['1000' => '2400.00', '1010' => '240.00'], '2640.00', '387.82', '20680.00',
            ['580.89', '773.16', '2059.11', '2163.14', '62.73', '22676.38', '3413.16']];
        yield 'Licenciement à 15 ans' => ['2026-02-28', self::employee('2100.00', '1.3', '2011-03-01', '2026-02-28', ExitReason::PersonalDismissal, '2025-12-29'),
            new PayslipVariables(rates: ['1010' => BigDecimal::of('10')], severance: new Severance(Money::euros('2310.00'))), 'N3E2', 'workers',
            ['1000' => '2100.00', '1010' => '210.00'], '2310.00', '495.26', '9625.00',
            ['512.14', '524.12', '1797.86', '1892.49', '24.60', '11398.26', '2834.12']];

        yield 'Départ à la retraite à 22 ans' => ['2026-05-31', self::employee('2700.00', '2.0', '2004-06-01', '2026-05-31', ExitReason::Retirement, '2026-03-02'),
            new PayslipVariables(severance: new Severance(Money::euros('2907.53'))), 'N4E3', 'workers',
            ['1000' => '2700.00', '1015' => '207.53', '1520' => '7268.83'], '10176.36', null, null,
            ['2104.65', '4411.11', '8071.71', '8394.15', '167.88', '7903.83', '14587.47']];

        yield 'Lucie Perrin, TAM malade' => ['2026-03-31', self::employee('2600.00', '6', '2020-09-01'), self::sick('1010', '5', '70', ['1221' => '70'], '377.55', '2026-03-09'), 'TAM-N6E1', 'supervisors',
            ['1000' => '2600.00', '1010' => '130.00', '1210' => '-1199.98', '1221' => '754.99'], '2285.01', '295.22', null,
            ['506.93', '713.43', '1778.08', '1872.00', '112.32', '1665.76', '2998.44']];
        $vasseur = new PayslipEmployee('Paul Vasseur', true, ContractType::Permanent, '151.67', Money::euros('4650.00'), BigDecimal::of('9.9'), new \DateTimeImmutable('2012-09-03'));
        yield 'Paul Vasseur, cadre malade' => ['2026-11-30', $vasseur, new PayslipVariables(quantities: ['1210' => BigDecimal::of('70'), '1221' => BigDecimal::of('70')], amounts: ['1400' => Money::euros('322.50'), '1221' => Money::euros('377.55')], sickLeaveFrom: new \DateTimeImmutable('2026-11-16')), 'C-N8E1', 'executives',
            ['1000' => '4650.00', '1400' => '322.50', '1210' => '-2146.11', '1221' => '1706.82'], '4533.21', '98.37', null,
            ['982.43', '1945.87', '3550.78', '3710.50', '367.34', '2860.94', '6479.08']];
        yield 'Mehdi Benali, arrêté un jeudi' => ['2026-02-28', self::employee('2150.00', '5.3', '2019-04-01'), self::sick('1010', '6', '49', ['1221' => '28'], '122.80', '2026-02-05'), 'N3E2', 'workers',
            ['1000' => '2150.00', '1010' => '129.00', '1210' => '-694.60', '1221' => '274.11'], '1858.51', '398.28', null,
            ['418.03', '427.32', '1440.48', '1522.25', '80.68', '1359.80', '2285.83']];

        yield 'N4E2 en juin 2025 (grille du 01/03/2025)' => ['2025-06-30', self::employee('1950.00', '1.5', '2016-05-02'), new PayslipVariables(), 'N4E2', 'workers',
            ['1000' => '1950.00', '1015' => '122.63'], '2072.63', '431.11', null,
            ['462.65', '322.86', '1609.98', '1697.84', '25.47', '1584.51', '2395.49']];

        yield 'Apprenti de 22 ans' => ['2026-10-31', new PayslipEmployee('Apprenti', false, ContractType::Apprenticeship, '151.67', Money::euros('1150.46'), null, new \DateTimeImmutable('2025-09-01')), new PayslipVariables(), 'N3E1', 'workers',
            ['1000' => '1150.46'], '1150.46', '458.00', null,
            ['75.94', '63.72', '1074.52', '0.00', '0.00', '1074.52', '1214.18']];
    }

    /**
     * @param array<string, string> $lines
     * @param list<string>          $totals
     */
    #[DataProvider('cases')]
    public function testTheEngineMeetsTheReviewScript(string $day, PayslipEmployee $employee, PayslipVariables $variables, string $level, string $category, array $lines, string $gross, ?string $reduction, ?string $outside, array $totals): void
    {
        $snapshot = self::withAgreement($day);
        $payslip = PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), PayslipAdjustments::none(), AgreementTerms::at(self::agreement(), $snapshot), $level, $category));

        $grossLines = [];
        foreach ($payslip->rows as $row) {
            if (\in_array($row->code, ['1000', '1010', '1015', '1150', '1210', '1220', '1221', '1225', '1226', '1230', '1300', '1310', '1350', '1400', '1520'], true)) {
                $grossLines[$row->code] = self::amount($row->employeeAmount);
            }
        }
        ksort($grossLines);
        ksort($lines);
        self::assertSame($lines, $grossLines, 'Lignes de brut');
        self::assertSame($gross, self::amount($payslip->gross), 'Brut');
        $made = $payslip->generalReduction?->amount;
        self::assertSame($reduction ?? '0.00', self::amount(null === $made || $made->isZero() ? null : $made), 'Réduction générale');
        self::assertSame($outside, null === ($row = $payslip->row('3100')) ? null : self::amount($row->employeeAmount), 'Indemnité hors du brut');
        $t = $payslip->totals;
        self::assertSame($totals, array_map(self::amount(...), [$t->employeeContributions, $t->employerContributions, $t->netSocial, $t->netTaxable, $t->withholdingTax, $t->netPay, $t->employerCost]), 'Totaux');
    }

    /**
     * The hours « Proposer le maintien » fills for each arrest above, from the day-by-day rule (law against art. 35, 35 bis
     * and 36, the higher rate of each day, Monday to Friday): what the script prints and the payslips above take.
     *
     * @return iterable<string, array{string, string, string, string, string, array<array-key, string>}>
     */
    public static function arrests(): iterable
    {
        yield 'Fournier, ouvrier, lundi 12/10/2026' => ['workers', '2021-10-11', '2026-10-12', '2026-10-21', '56.00', ['1221' => '35.00']];
        yield 'Perrin, TAM, lundi 09/03/2026' => ['supervisors', '2020-09-01', '2026-03-09', '2026-03-20', '70.00', ['1221' => '70.00']];
        yield 'Vasseur, cadre, lundi 16/11/2026' => ['executives', '2012-09-03', '2026-11-16', '2026-11-27', '70.00', ['1221' => '70.00']];
        // Art. 35: « à partir du 4e jour habituellement travaillé » - Thursday, Friday and Monday wait, Tuesday is paid.
        yield 'Benali, ouvrier, jeudi 05/02/2026' => ['workers', '2019-04-01', '2026-02-05', '2026-02-13', '49.00', ['1221' => '28.00']];
    }

    /** @param array<array-key, string> $expected */
    #[DataProvider('arrests')]
    public function testTheProposalMeetsTheReviewScript(string $category, string $hired, string $first, string $last, string $absence, array $expected): void
    {
        $snapshot = self::withAgreement($last);
        $proposal = AgreementSickPay::propose(LegalSickPayTerms::at($snapshot), AgreementTerms::at(self::agreement(), $snapshot)->sickPay(), $category, new \DateTimeImmutable($hired), new \DateTimeImmutable($first), new \DateTimeImmutable($last), SickPayCounters::none());
        $month = SickPayMonth::of($proposal, new \DateTimeImmutable($last), '151.67');

        $hours = [];
        foreach ($month->rights() as $right) {
            $code = SickPayOrigin::Legal === $right->origin ? (1 === $right->period ? '1220' : '1225') : (1 === $right->period ? '1221' : '1226');
            $hours[$code] = (string) $month->hours($right)->toScale(2);
        }
        ksort($hours);
        self::assertSame($expected, $hours);
        self::assertSame($absence, (string) $month->absenceHours->toScale(2));
    }

    /** The conventional minima the « Contrôles » card reads, and an apprentice's of 21 and more (D6222-26). */
    public function testTheMinimaMeetTheReviewScript(): void
    {
        foreach ([['2026-09-30', 'N2E2', '1872.00'], ['2026-06-30', 'TAM-N6E1', '2262.00'], ['2025-06-30', 'N4E2', '1882.00']] as [$day, $level, $expected]) {
            $snapshot = self::withAgreement($day);
            $clause = AgreementTerms::at(self::agreement(), $snapshot)->minimumWage();
            self::assertNotNull($clause);
            $minimum = AgreementMinimum::of($clause, $level, BigDecimal::of('151.67'), $snapshot->decimal('social.smic_hourly'));
            self::assertSame([$expected, false], [self::amount($minimum?->amount), $minimum?->smicApplies], $day.' '.$level);
        }

        $snapshot = self::withAgreement('2026-10-31');
        $target = AgreementMinimum::of(AgreementTerms::at(self::agreement(), $snapshot)->minimumWage() ?? throw new \LogicException(), 'N3E1', BigDecimal::of('151.67'), $snapshot->decimal('social.smic_hourly'));
        self::assertSame('1150.46', self::amount(PayslipControls::apprenticeMinimum($snapshot, new \DateTimeImmutable('2004-03-15'), new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable('2026-10-31'), $target?->fullTime)));
    }

    /** @param array<array-key, string> $kept hours by rubrique */
    private static function sick(string $bonus, string $rate, string $absent, array $kept, string $ijss, string $from, AbsenceMethod $method = AbsenceMethod::BEFORE_THE_CHOICE): PayslipVariables
    {
        $quantities = ['1210' => BigDecimal::of($absent)];
        foreach ($kept as $code => $hours) {
            $quantities[$code] = BigDecimal::of($hours);
        }

        return new PayslipVariables(quantities: $quantities, amounts: ['1221' => Money::euros($ijss)], rates: [$bonus => BigDecimal::of($rate)], sickLeaveFrom: new \DateTimeImmutable($from), absenceMethod: $method);
    }

    private static function employee(string $salary, string $tax, string $hired, ?string $last = null, ?ExitReason $reason = null, ?string $notified = null): PayslipEmployee
    {
        $date = static fn (?string $day): ?\DateTimeImmutable => null === $day ? null : new \DateTimeImmutable($day);

        return new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros($salary), BigDecimal::of($tax), new \DateTimeImmutable($hired), $date($last), $reason, $date($notified));
    }

    private static function amount(?Money $money): string
    {
        return (string) ($money ?? Money::zero())->toDecimal();
    }
}
