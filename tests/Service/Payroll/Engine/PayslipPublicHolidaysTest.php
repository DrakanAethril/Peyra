<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The public holidays of IDCC 1979 (step 9D.4; avenant n° 6 of 15 December 2009, art. 6; avenant n° 2, art. 11.3; art. 26.1 of the
 * convention) and the seasonal contract on a payslip. The barman of the prepared case: 2 047,55 for 39 hours a week, hired on
 * 2 June 2020. Every amount is worked out from the texts, none read from the engine; the totals of the two July come from the
 * reference script of step 4.3c (reference/bulletins_4_3c.py), given these gross lines, then the provident of the branch added by hand
 * (step 9D.5: 0,43 % of the gross on each side; on the employee's side it and the CSG and CRDS on the employer's part come off).
 */
final class PayslipPublicHolidaysTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    private const array JULY = ['1102' => '6', '1110' => '2', '1411' => '46'];

    /** 6 h at 20 %, 2 h at 50 %, the two meals of the 14th added to the 44 of the 22 other days worked. */
    public function testAWholeJulyWithTheFourteenthWorked(): void
    {
        $payslip = $this->payslip('2026-07-31', new PayslipVariables(quantities: $this->quantities(self::JULY), publicHolidays: ['2026-07-14' => PublicHolidayEntry::WorkedPaid]));

        // 46 × 4,35 = 200,10.
        self::assertSame(['46', '4.35', '200.10'], $this->line($payslip->row('1411')));
        // (2 047,55 + 200,10) ÷ 151,67 = 14,8193; × 1,10 = 16,3012, × 17,33 h; × 1,20 = 17,7832, × 6; × 1,50 = 22,2290, × 2.
        self::assertSame(['17.33', '16.3012', '282.50'], $this->line($payslip->row('1105')));
        self::assertSame(['6', '17.7832', '106.70'], $this->line($payslip->row('1102')));
        self::assertSame(['2', '22.2290', '44.46'], $this->line($payslip->row('1110')));
        // The day, 169 × 12 ÷ 52 ÷ 5 = 7,80 h, at (2 047,55 + 282,50) ÷ 169 = 13,7873, the meals left out (art. 26.1): 107,54.
        $holiday = $payslip->row('1155');
        self::assertNotNull($holiday);
        self::assertSame(['7.80', '13.7873', '107.54'], $this->line($holiday));
        self::assertSame('Jour férié payé en plus', $holiday->label);
        self::assertSame('agreement.idcc_1979.public_holidays', $holiday->explanation->source?->key);
        self::assertStringContainsString('14/07/2026 : travaillé, compensé par une journée payée (avenant n° 6, art. 6)', implode(' ', $holiday->explanation->notes));
        // The day is no overtime: the reductions keep 282,50 + 106,70 + 44,46 = 433,66 and 25,33 h.
        self::assertSame(['433.66', '-49.05'], [(string) $payslip->row('2910')?->base, $this->amount($payslip->row('2910')?->employeeAmount)]);
        self::assertSame(['25.33', '-38.00'], [(string) $payslip->row('2920')?->base, $this->amount($payslip->row('2920')?->employerAmount)]);
        // 2 047,55 + 282,50 + 106,70 + 44,46 + 107,54 + 200,10. Reduction: SMIC 1 823,03 + 25,33 × 12,02 = 2 127,50; C 0,1952.
        self::assertSame(['2788.85', '2127.50', '544.38'], [$this->amount($payslip->gross), $this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
        // 2 788,85 × 0,43 % = 11,99 a side: 562,87 + 11,99 + 1,16 of CSG and CRDS on the employer's part = 576,02; 642,48 + 11,99;
        // the exempt overtime loses 433,66 × 0,43 % = 1,86.
        self::assertSame(['11.99', '11.99'], [$this->amount($payslip->row('2052')?->employeeAmount), $this->amount($payslip->row('2052')?->employerAmount)]);
        self::assertSame(['576.02', '654.47', '2212.83', '1918.62', '402.83', '2012.73', '57.56', '1955.17', '3443.32'], $this->totals($payslip));
    }

    /** July 2025, a month of the same 22 days besides the 14th: a meal at 4,22, the reductions of that year. */
    public function testAWholeJulyOf2025(): void
    {
        $payslip = $this->payslip('2025-07-31', new PayslipVariables(quantities: $this->quantities(self::JULY), publicHolidays: ['2025-07-14' => PublicHolidayEntry::WorkedPaid]));

        // 46 × 4,22 = 194,12; (2 047,55 + 194,12) ÷ 151,67 = 14,7799.
        self::assertSame(['46', '4.22', '194.12'], $this->line($payslip->row('1411')));
        self::assertSame(['17.33', '16.2579', '281.75'], $this->line($payslip->row('1105')));
        self::assertSame(['6', '17.7359', '106.42'], $this->line($payslip->row('1102')));
        self::assertSame(['2', '22.1699', '44.34'], $this->line($payslip->row('1110')));
        // (2 047,55 + 281,75) ÷ 169 = 13,7828; × 7,80.
        self::assertSame(['7.80', '13.7828', '107.51'], $this->line($payslip->row('1155')));
        // SMIC 1 801,80 + 25,33 × 11,88 = 2 102,72; C 0,1115.
        self::assertSame(['2781.69', '2102.72', '310.16'], [$this->amount($payslip->gross), $this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
        // 2 781,69 × 0,43 % = 11,96 a side.
        self::assertSame(['574.62', '666.13', '2207.07', '1913.73', '401.75', '2012.95', '57.41', '1955.54', '3447.82'], $this->totals($payslip));
    }

    /**
     * @param array<string, PublicHolidayEntry> $entries
     * @param list<string>                      $expected the line, none when empty
     */
    #[DataProvider('days')]
    public function testWhatADayPays(string $day, array $entries, array $expected, string $hiredOn = '2020-06-02'): void
    {
        self::assertSame($expected, $this->line($this->payslip($day, new PayslipVariables(publicHolidays: $entries), $this->barman($hiredOn))->row('1155')));
    }

    /** @return iterable<string, array{0: string, 1: array<string, PublicHolidayEntry>, 2: list<string>, 3?: string}> without a meal the average rate is 2 304,90 ÷ 169 = 13,6385 */
    public static function days(): iterable
    {
        yield 'nothing said: off, the salary pays the day already' => ['2026-07-31', [], []];
        yield 'worked, given back as rest' => ['2026-07-31', ['2026-07-14' => PublicHolidayEntry::WorkedRest], []];
        yield 'worked before a year of seniority' => ['2026-07-31', ['2026-07-14' => PublicHolidayEntry::Worked], [], '2025-07-15'];
        yield 'a compensation the seniority does not give is left out' => ['2026-07-31', ['2026-07-14' => PublicHolidayEntry::WorkedPaid], [], '2025-07-15'];
        yield 'a year to the day' => ['2026-07-31', ['2026-07-14' => PublicHolidayEntry::WorkedPaid], ['7.80', '13.6385', '106.38'], '2025-07-14'];
        yield 'a guaranteed day fallen on a day of rest' => ['2026-08-31', ['2026-08-15' => PublicHolidayEntry::RestPaid], ['7.80', '13.6385', '106.38']];
        yield '1 May worked, without seniority' => ['2026-05-31', ['2026-05-01' => PublicHolidayEntry::WorkedPaid], ['7.80', '13.6385', '106.38'], '2026-04-01'];
        yield '1 May worked and 14 May worked: two days' => ['2026-05-31', ['2026-05-14' => PublicHolidayEntry::WorkedPaid, '2026-05-01' => PublicHolidayEntry::WorkedPaid], ['15.60', '13.6385', '212.76']];
        yield '1 May worked, never given back as rest' => ['2026-05-31', ['2026-05-01' => PublicHolidayEntry::WorkedRest], []];
        yield '1 May worked and 14 May worked, a year not reached' => ['2026-05-31', ['2026-05-14' => PublicHolidayEntry::WorkedPaid, '2026-05-01' => PublicHolidayEntry::WorkedPaid], ['7.80', '13.6385', '106.38'], '2025-09-01'];
    }

    /**
     * An apprentice born on 2 February 2009, hired on 1 September 2025, 653,46 for 35 hours a week: the 14th worked is paid twice whatever
     * their seniority (avenant n° 2, art. 11.3), 7 h × 653,46 ÷ 151,67 = 4,3084. Of age, before a year, nothing.
     */
    public function testAMinorApprentice(): void
    {
        $apprentice = static fn (string $bornOn): PayslipEmployee => new PayslipEmployee('Apprenti', false, ContractType::Apprenticeship, '151.67', Money::euros('653.46'), BigDecimal::zero(), new \DateTimeImmutable('2025-09-01'), bornOn: new \DateTimeImmutable($bornOn));
        $variables = new PayslipVariables(publicHolidays: ['2026-07-14' => PublicHolidayEntry::WorkedPaid]);

        $row = $this->payslip('2026-07-31', $variables, $apprentice('2009-02-02'))->row('1155');
        self::assertSame(['7.00', '4.3084', '30.16'], $this->line($row));
        self::assertStringContainsString('apprenti mineur', implode(' ', $row->explanation->notes ?? []));
        // Eighteen on the day itself.
        self::assertNull($this->payslip('2026-07-31', $variables, $apprentice('2008-07-14'))->row('1155'));
        self::assertNotNull($this->payslip('2026-07-31', $variables, $apprentice('2008-07-15'))->row('1155'));
    }

    /** The other conventions guarantee no day, and a dossier without one neither: the line never comes, whatever is entered. */
    public function testNothingWithoutTheGuarantee(): void
    {
        foreach (['3222', '0787', '1486', null] as $idcc) {
            self::assertNull($this->payslip('2026-07-31', new PayslipVariables(publicHolidays: ['2026-07-14' => PublicHolidayEntry::WorkedPaid]), idcc: $idcc)->row('1155'), (string) $idcc);
        }
    }

    /**
     * The last month of a seasonal contract (1 June to 30 September 2026), 6 900,00 before it: no end-of-contract indemnity (L1243-10)
     * nor CPF-CDD contribution (L6331-6), the compensatory leave due (L1242-16). The ordinary contract keeps both.
     */
    public function testTheEndOfASeasonalContract(): void
    {
        $payslips = [];
        foreach ([0, null] as $season) {
            $employee = new PayslipEmployee('Saisonnier', false, ContractType::FixedTerm, '169', Money::euros('2047.55'), BigDecimal::of('3'), new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-09-30'), ExitReason::FixedTermEnd, contractEndsOn: new \DateTimeImmutable('2026-09-30'), seasonMonthsBefore: $season);
            $payslips[] = $this->payslip('2026-09-30', new PayslipVariables(amounts: ['1500' => Money::euros('6900.00')], compensatoryLeave: new PaidLeave('70.2', '9', '9', Money::euros('6900.00'))), $employee);
        }
        [$seasonal, $ordinary] = $payslips;

        self::assertNull($seasonal->row('1500'));
        self::assertNull($seasonal->row('2655'));
        // (6 900,00 + 2 304,90) × 10 % = 920,49, against 70,20 h × 13,6385 = 957,42 kept.
        self::assertSame('957.42', $this->amount($seasonal->row('1320')?->employeeAmount));
        self::assertSame('3262.32', $this->amount($seasonal->gross));
        // (6 900,00 + 2 304,90) × 10 %; then 10 % of 9 204,90 + 920,49.
        self::assertSame(['920.49', '1012.54'], [$this->amount($ordinary->row('1500')?->employeeAmount), $this->amount($ordinary->row('1320')?->employeeAmount)]);
        // 2 304,90 + 920,49 + 1 012,54 = 4 237,93, × 1 %.
        self::assertSame('42.38', $this->amount($ordinary->row('2655')?->employerAmount));
    }

    /** @param array<int|string, string> $entered @return array<int|string, BigDecimal> */
    private function quantities(array $entered): array
    {
        return array_map(BigDecimal::of(...), $entered);
    }

    private function barman(string $hiredOn = '2020-06-02'): PayslipEmployee
    {
        return new PayslipEmployee('Barman', false, ContractType::Permanent, '169', Money::euros('2047.55'), BigDecimal::of('3'), new \DateTimeImmutable($hiredOn));
    }

    private function payslip(string $day, PayslipVariables $variables, ?PayslipEmployee $employee = null, ?string $idcc = '1979'): Payslip
    {
        $regulatory = null === $idcc ? self::regulatoryOn($day) : self::withAgreement($day, $idcc);
        $variables = new PayslipVariables($variables->quantities, $variables->amounts, compensatoryLeave: $variables->compensatoryLeave, absenceMethod: AbsenceMethod::AverageHours, publicHolidays: $variables->publicHolidays);

        return PayslipCalculator::calculate(new PayslipInput($employee ?? $this->barman(), $variables, $regulatory, self::demoPlan(true), new PayslipEstablishment('8.69', '2.1', null, '169'), PayslipYearToDate::none(), agreement: null === $idcc ? null : AgreementTerms::at(self::agreement($idcc), $regulatory)));
    }

    /** @return list<string> employee's and employer's contributions, net social, net taxable, exempt overtime, net before tax, tax, net to pay, cost */
    private function totals(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->exemptOvertime, $totals->netBeforeTax, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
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
