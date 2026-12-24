<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementOvertime;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A collective time of 39 hours a week, IDCC 1979 (step 9D.2; avenant n° 2 of 5 February 2007, art. 3 and 4): the base salary
 * pays 151.67 hours, the 17.33 others of the month's 169 are overtime at 10 %, then 20 % from the 40th hour of a week and
 * 50 % from the 44th. Every amount is worked out from the texts, none read from the engine.
 */
final class PayslipStructuralHoursTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAMonthWithOvertime(): void
    {
        $payslip = $this->payslip('2026-07-31', '2047.55', new PayslipVariables(quantities: ['1102' => BigDecimal::of('6'), '1110' => BigDecimal::of('2')]));

        // 2 047,55 ÷ 151,67 = 13,5000. 17,33 h × 14,85 = 257,3505; 6 h × 16,20 = 97,20; 2 h × 20,25 = 40,50.
        self::assertSame(['151.67', '13.5000', '2047.55'], $this->line($payslip->row('1000')));
        self::assertSame(['17.33', '14.8500', '257.35'], $this->line($payslip->row('1105')));
        self::assertSame(['6', '16.2000', '97.20'], $this->line($payslip->row('1102')));
        self::assertSame(['2', '20.2500', '40.50'], $this->line($payslip->row('1110')));
        self::assertSame(['1000', '1105', '1102', '1110'], \array_slice(array_map(static fn (PayslipRow $row): string => $row->code, $payslip->rows), 0, 4));
        self::assertSame('2442.60', $this->amount($payslip->gross));
        // The three premiums are read in the clause.
        foreach (['1105' => 'from_36', '1102' => 'from_40', '1110' => 'from_44'] as $code => $path) {
            $source = $payslip->row((string) $code)?->explanation->source;
            self::assertSame(['agreement.idcc_1979.overtime_bands', $path], [$source?->key, $source?->path]);
        }

        // All of it is overtime: 395,05 × 11,31 % = 44,68; 25,33 h × 1,50 = 37,995 → 38,00.
        self::assertSame(['395.05', '-44.68'], [(string) $payslip->row('2910')?->base, $this->amount($payslip->row('2910')?->employeeAmount)]);
        self::assertSame(['25.33', '-38.00'], [(string) $payslip->row('2920')?->base, $this->amount($payslip->row('2920')?->employerAmount)]);
        // The SMIC of a full time, whole, and that of the 25,33 h: 1 823,03 + 304,47 = 2 127,50.
        // (3 × 2 127,50 ÷ 2 442,60 − 1) ÷ 2 = 0,8065; 0,02 + 0,3781 × 0,8065^1,75 = 0,2795; × 2 442,60 = 682,71.
        self::assertSame(['2127.50', '682.71'], [$this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
        // 395,05 − deductible CSG 395,05 × 98,25 % × 6,80 % (26,39) − the provident of the branch, 0,43 % (1,70; step 9D.5).
        self::assertSame('366.96', $this->amount($payslip->totals->exemptOvertime));
    }

    public function testAMonthOf2025(): void
    {
        $payslip = $this->payslip('2025-11-30', '2502.56');

        // 16,50 €/h: 17,33 h × 18,15 = 314,5395.
        self::assertSame(['17.33', '18.1500', '314.54'], $this->line($payslip->row('1105')));
        self::assertSame(['2817.10', '-35.57', '-26.00'], [$this->amount($payslip->gross), $this->amount($payslip->row('2910')?->employeeAmount), $this->amount($payslip->row('2920')?->employerAmount)]);
        // 1 801,80 + 17,33 × 11,88 = 2 007,68; (0,3193 ÷ 0,6) × (1,6 × 2 007,68 ÷ 2 817,10 − 1) = 0,0747.
        self::assertSame(['2007.68', '210.44'], [$this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
    }

    /**
     * Paid leave is paid at the pay of a month of 39 hours: 2 304,90 ÷ 169 = 13,6385, or ÷ the 163,80 hours of the 21 working
     * days of January. With the whole pay kept, the structural hours count whole (BOSS, « réputées réalisées »).
     */
    #[DataProvider('leaves')]
    public function testPaidLeaveKeepsThemWhole(AbsenceMethod $method, string $rate, string $amount): void
    {
        $payslip = $this->payslip('2026-01-31', '2047.55', new PayslipVariables(paidLeave: new PaidLeave('39', '6', '30', Money::euros('20000.00')), absenceMethod: $method));

        self::assertSame(['39', $rate, '-'.$amount], $this->line($payslip->row('1300')));
        self::assertSame(['39', $rate, $amount], $this->line($payslip->row('1310')));
        self::assertSame(['2304.90', '257.35', '17.33'], [$this->amount($payslip->gross), (string) $payslip->row('2910')?->base, (string) $payslip->row('2920')?->base]);
        // 1 823,03 + 17,33 × 12,02 = 2 031,34.
        self::assertSame(['2031.34', '664.50'], [$this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
    }

    /** @return iterable<string, array{AbsenceMethod, string, string}> */
    public static function leaves(): iterable
    {
        yield 'average hours' => [AbsenceMethod::AverageHours, '13.6385', '531.90'];
        yield 'real hours' => [AbsenceMethod::RealHours, '14.0714', '548.78'];
    }

    /**
     * 39 hours of sickness paid nothing: the structural hours, their pay and the SMIC in the ratio of the salary due to the whole
     * month's (BOSS; L3121-31; D241-7 IV).
     *
     * @param list<string> $expected the absence, the pay and the hours of the reductions, both amounts, the SMIC
     */
    #[DataProvider('absences')]
    public function testAnAbsenceNotPaidTakesItsShare(AbsenceMethod $method, array $expected): void
    {
        $payslip = $this->payslip('2026-01-31', '2047.55', new PayslipVariables(quantities: ['1210' => BigDecimal::of('39')], absenceMethod: $method));

        self::assertSame($expected, [
            $this->amount($payslip->row('1210')?->employeeAmount),
            (string) $payslip->row('2910')?->base, (string) $payslip->row('2920')?->base,
            $this->amount($payslip->row('2910')?->employeeAmount), $this->amount($payslip->row('2920')?->employerAmount),
            $this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount),
        ]);
        // The payslip prints the hours of the contract; the absence is a line.
        self::assertSame(['17.33', '14.8500', '257.35'], $this->line($payslip->row('1105')));
        self::assertStringContainsString('salaire dû', (string) $payslip->row('2910')?->explanation->base);
        self::assertStringContainsString('salaire dû', (string) $payslip->row('2920')?->explanation->base);
    }

    /** @return iterable<string, array{AbsenceMethod, list<string>}> */
    public static function absences(): iterable
    {
        // Due 1 773,00 of 2 304,90: 17,33 h → 13,33; 257,35 → 197,96; 1 823,03 → 1 402,33, + 13,33 × 12,02 = 160,23.
        yield 'average hours' => [AbsenceMethod::AverageHours, ['-531.90', '197.96', '13.33', '-22.39', '-20.00', '1562.56', '511.16']];
        // Due 1 756,12: 13,20 h; 196,08.
        yield 'real hours' => [AbsenceMethod::RealHours, ['-548.78', '196.08', '13.20', '-22.18', '-19.80', '1547.64', '506.29']];
    }

    /**
     * The same 39 hours of sickness kept at 90 % (1220): 39 × 13,6385 × 90 % = 478,71, due 2 304,90 − 531,90 + 478,71 = 2 251,71.
     * 17,33 h × 2 251,71 ÷ 2 304,90 = 16,93; 257,35 → 251,41; the SMIC 1 780,96 + 16,93 × 12,02 (203,50) = 1 984,46.
     */
    public function testASicknessKeptInPart(): void
    {
        $payslip = $this->payslip('2026-01-31', '2047.55', new PayslipVariables(quantities: ['1210' => BigDecimal::of('39'), '1220' => BigDecimal::of('39')], absenceMethod: AbsenceMethod::AverageHours));

        self::assertSame(['478.71', '2251.71'], [$this->amount($payslip->row('1220')?->employeeAmount), $this->amount($payslip->gross)]);
        self::assertSame(['16.93', '251.41', '1984.46'], [(string) $payslip->row('2920')?->base, (string) $payslip->row('2910')?->base, $this->amount($payslip->generalReduction?->smic)]);
    }

    /** Hired on the 16th: the fifteen days before come off the whole monthly pay, 2 304,90 ÷ 31 = 74,3516. */
    public function testAMonthBegun(): void
    {
        $payslip = $this->payslip('2026-01-31', '2047.55', hiredOn: '2026-01-16');

        self::assertSame(['15', '74.3516', '-1115.27'], $this->line($payslip->row('1230')));
        self::assertSame(['8.94', '132.83'], [(string) $payslip->row('2920')?->base, (string) $payslip->row('2910')?->base]);
    }

    /**
     * The worked example of net-entreprises (fiche 3350): 2 500,00 a month for 169 hours, 312,44 of it for the 17,33 structural
     * ones, 130 hours worked: 13,33 hours to declare.
     */
    public function testTheExampleOfNetEntreprises(): void
    {
        $payslip = $this->payslip('2026-01-31', '2187.56', new PayslipVariables(quantities: ['1200' => BigDecimal::of('39')]), adjustments: PayslipAdjustments::none()->withForced(['1105' => new PayslipForcing(employeeRate: BigDecimal::of('18.029'))]));

        self::assertSame(['312.44', '14.7929'], [$this->amount($payslip->row('1105')?->employeeAmount), (string) $payslip->row('1200')?->employeeRate]);
        self::assertSame(['1923.08', '13.33', '240.34'], [$this->amount($payslip->gross), (string) $payslip->row('2920')?->base, (string) $payslip->row('2910')?->base]);
    }

    /** A full time of 35 hours in the same establishment: no structural hour, its 36th to 39th hours ordinary overtime at 10 %. */
    public function testAFullTimeOfThirtyFiveHours(): void
    {
        $payslip = $this->payslip('2026-07-31', '1900.00', new PayslipVariables(quantities: ['1101' => BigDecimal::of('10'), '1102' => BigDecimal::of('2')]), hours: '151.67');

        self::assertNull($payslip->row('1105'));
        self::assertSame(['151.67', '12.5272', '1900.00'], $this->line($payslip->row('1000')));
        self::assertSame(['10', '13.7799', '137.80'], $this->line($payslip->row('1101')));
        self::assertSame(['2', '15.0326', '30.07'], $this->line($payslip->row('1102')));
        self::assertSame(['167.87', '-18.99', '-18.00'], [(string) $payslip->row('2910')?->base, $this->amount($payslip->row('2910')?->employeeAmount), $this->amount($payslip->row('2920')?->employerAmount)]);
        // The SMIC of the legal month, whole: 1 823,03 + 12 × 12,02 - not 151,67/169 of it.
        self::assertSame(['1967.27', '726.03'], [$this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
    }

    /** A part time is measured against the legal month: 104 h ÷ 151,67 h. */
    public function testAPartTime(): void
    {
        $payslip = $this->payslip('2026-07-31', '1300.00', hours: '104');

        self::assertNull($payslip->row('1105'));
        // 1 823,03 × 104 ÷ 151,67 = 1 250,05.
        self::assertSame('1250.05', $this->amount($payslip->generalReduction?->smic));
    }

    /** Without the clause, 169 hours stay the base's: nothing is structural, and 1105 and 1102 pay nothing. */
    public function testNothingWithoutTheClause(): void
    {
        foreach (['3222', '0787', null] as $idcc) {
            $payslip = $this->payslip('2026-07-31', '2366.00', new PayslipVariables(quantities: ['1102' => BigDecimal::of('6'), '1110' => BigDecimal::of('2')]), hours: '169', idcc: $idcc);
            self::assertNull($payslip->row('1105'));
            self::assertNull($payslip->row('1102'));
            self::assertSame(['169', '14.0000', '2366.00'], $this->line($payslip->row('1000')));
            self::assertSame(['2', '21.0000', '42.00'], $this->line($payslip->row('1110')));
            self::assertSame('social.overtime.premium', $payslip->row('1110')?->explanation->source?->key);
        }
    }

    /**
     * The hours typed week by week go to the bands of the convention: from the 40th for 39 hours, from the 36th for 35.
     *
     * @param list<string>          $weeks
     * @param array<string, string> $expected by rubrique
     */
    #[DataProvider('weeks')]
    public function testTheHoursOfEachWeek(string $contract, array $weeks, array $expected): void
    {
        $clause = $this->terms('2026-07-31', '1979')->overtimeBands();
        self::assertNotNull($clause);
        $hours = AgreementOvertime::hoursByCode($clause->beyond(BigDecimal::of($contract)), array_map(BigDecimal::of(...), $weeks), self::demoPlan(true));

        self::assertSame([], $hours['missing']);
        self::assertSame($expected, array_map(strval(...), $hours['hours']));
    }

    /** @return iterable<string, array{string, list<string>, array<int|string, string>}> */
    public static function weeks(): iterable
    {
        yield 'a week of 44 h, one of 41 h' => ['169', ['5', '2'], ['1102' => '6', '1110' => '1']];
        yield '35 hours: a week of 44 h, one of 37 h' => ['151.67', ['9', '2'], ['1101' => '6', '1102' => '4', '1110' => '1']];
        // 160,33 h a month are 37 a week: the 38th and 39th hours, then the 40th.
        yield '37 hours: a week of 40 h' => ['160.33', ['3'], ['1101' => '2', '1102' => '1']];
    }

    public function testTheWeeksTypedStartAfterTheContract(): void
    {
        self::assertNull(AgreementOvertime::weeks('129', 40)['error']);
        self::assertStringContainsString('au-delà de la 39e', (string) AgreementOvertime::weeks('130', 40)['error']);
    }

    /**
     * The « Contrôles » card. July 2026 has a day in five weeks: 20 hours at most between the 40th and the 43rd.
     *
     * @param array<int|string, string> $entered
     */
    #[DataProvider('controls')]
    public function testTheControlOfTheMonth(string $hours, array $entered, bool $partTime, ?bool $fault, string $text = '', string $without = ''): void
    {
        $payslip = $this->payslip('2026-07-31', '1900.00', new PayslipVariables(quantities: array_map(BigDecimal::of(...), $entered)), hours: $hours, without: $without);
        $control = AgreementOvertime::control($this->terms('2026-07-31', '1979'), $payslip, $partTime, new \DateTimeImmutable('2026-07-01'), BigDecimal::of($hours));

        self::assertSame($fault, $control['fault'] ?? null, $control['text'] ?? '');
        self::assertStringContainsString($text, str_replace("\u{a0}", ' ', $control['text'] ?? ''));
    }

    /** @return iterable<string, array{0: string, 1: array<int|string, string>, 2: bool, 3: ?bool, 4?: string, 5?: string}> hours of the contract, hours entered, part time, fault, text, rubrique left out of the plan */
    public static function controls(): iterable
    {
        yield 'the contract alone' => ['169', [], false, false, '17,33 h structurelles'];
        yield 'with hours of the month' => ['169', ['1102' => '6', '1110' => '2'], false, false, '17,33 h structurelles et 8,00 h du mois'];
        yield 'the structural hours have no rubrique' => ['169', [], false, true, 'le bulletin en paie 0,00 h', '1105'];
        yield 'at the law’s rate' => ['169', ['1100' => '4'], false, true, '4,00 h au taux légal'];
        yield 'the 36th hour, already structural' => ['169', ['1101' => '4'], false, true, 'déjà payées chaque mois avec les heures structurelles'];
        yield 'the 44th hour before the 43rd' => ['169', ['1102' => '3', '1110' => '1'], false, true, 'il en faut au moins 4,00 h'];
        yield 'as many as the weeks have' => ['169', ['1102' => '20'], false, false];
        yield 'more than the weeks have' => ['169', ['1102' => '21'], false, true, 'plus que n’en ont les semaines du mois (20,00 h)'];
        yield '35 hours without overtime' => ['151.67', [], false, null];
        yield '35 hours, a week of 41 h' => ['151.67', ['1101' => '4', '1102' => '2'], false, false, ': 6,00 h du mois'];
        yield '35 hours, two weeks beyond the 39th' => ['151.67', ['1101' => '7', '1102' => '5'], false, true, 'il en faut au moins 8,00 h'];
        yield 'a part time' => ['104', ['1101' => '2'], true, true, 'heures complémentaires'];
    }

    private function payslip(string $day, string $salary, ?PayslipVariables $variables = null, string $hours = '169', ?string $idcc = '1979', string $hiredOn = '2024-09-02', ?PayslipAdjustments $adjustments = null, string $without = ''): Payslip
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, $hours, Money::euros($salary), BigDecimal::of('3'), new \DateTimeImmutable($hiredOn));
        $regulatory = null === $idcc ? self::regulatoryOn($day) : self::withAgreement($day, $idcc);
        $establishment = new PayslipEstablishment('8.69', '2.1', null, '1979' === $idcc ? '169' : $hours);
        $plan = array_values(array_filter(self::demoPlan(true), static fn (PayrollItemSpec $spec): bool => $without !== $spec->code));

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables ?? PayslipVariables::none(), $regulatory, $plan, $establishment, PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), null === $idcc ? null : $this->terms($day, $idcc)));
    }

    private function terms(string $day, string $idcc): AgreementTerms
    {
        return AgreementTerms::at(self::agreement($idcc), self::withAgreement($day, $idcc));
    }

    /** @return list<string> */
    private function line(?PayslipRow $row): array
    {
        return null === $row ? [] : [(string) $row->base, (string) $row->employeeRate, $this->amount($row->employeeAmount)];
    }

    private function amount(?Money $money): string
    {
        return null === $money ? '' : (string) $money->toDecimal();
    }
}
