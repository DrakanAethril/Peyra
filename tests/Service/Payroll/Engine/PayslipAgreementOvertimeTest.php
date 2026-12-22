<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementOvertime;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Overtime under IDCC 787 (step 9B.5b), art. 8.2.3.2: « les heures excédant 35 heures ouvrent droit à une majoration
 * conventionnelle de 10 % et celles qui excédent 39 heures ouvrent droit à la majoration légale » (25 % for the eight first
 * hours, up to the 43rd, 50 % beyond: L3121-36). Expected amounts written by hand from the texts.
 */
final class PayslipAgreementOvertimeTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /**
     * @param list<string>          $weeks
     * @param array<string, string> $expected
     */
    #[DataProvider('weeks')]
    public function testTheHoursOfEachWeekAreSharedAmongTheBands(array $weeks, array $expected): void
    {
        $clause = $this->terms('2026-03-31', '0787')->overtimeBands();
        self::assertNotNull($clause);
        $hours = AgreementOvertime::hoursByCode($clause, array_map(BigDecimal::of(...), $weeks), self::demoPlan(true));

        self::assertSame($expected, array_map(static fn (BigDecimal $quantity): string => (string) $quantity->strippedOfTrailingZeros(), $hours['hours']));
        self::assertSame([], $hours['missing']);
        self::assertEqualsCanonicalizing(['1101', '1100', '1110'], $hours['codes'], 'A proposal replaces the three.');
    }

    /** @return iterable<string, array{list<string>, array<int|string, string>}> */
    public static function weeks(): iterable
    {
        yield '39 h: four hours at 10 %' => [['4'], ['1101' => '4']];
        yield '40 h: the fortieth is the law’s' => [['5'], ['1101' => '4', '1100' => '1']];
        yield '45 h: 4 at 10 %, 4 at 25 %, 2 at 50 %' => [['10'], ['1101' => '4', '1100' => '4', '1110' => '2']];
        yield 'T06 in February: 2, 2, 2, 4' => [['2', '2', '2', '4'], ['1101' => '10']];
        yield 'T06 in March: 2, 2, 4, 6' => [['2', '2', '4', '6'], ['1101' => '12', '1100' => '2']];
        yield 'hours and a half' => [['4.5', '0', '1.5'], ['1101' => '5.5', '1100' => '0.5']];
        yield 'none' => [[], []];
    }

    public function testTheWeeksTyped(): void
    {
        self::assertSame(['4', '6', '2.5'], array_map(strval(...), AgreementOvertime::weeks(' 4 6  2,5 ')['weeks']));
        self::assertNotNull(AgreementOvertime::weeks('4 six')['error']);
        self::assertNotNull(AgreementOvertime::weeks('-4')['error']);
        self::assertNotNull(AgreementOvertime::weeks('140')['error']);
        self::assertNotNull(AgreementOvertime::weeks('1 1 1 1 1 1 1')['error']);
    }

    public function testTheWholePayslip(): void
    {
        $payslip = $this->payslip(['1101' => '12', '1100' => '2']);

        // 2 200,00 ÷ 151,67 = 14,5052; × 1,10 = 15,95572 → 15,9557; 12 h = 191,4684 → 191,47. × 1,25 = 18,1315; 2 h = 36,26.
        $row = $payslip->row('1101');
        self::assertNotNull($row);
        self::assertSame(['Heures supplémentaires à 10 %', '12', '15.9557', '191.47'], [$row->label, (string) $row->base, (string) $row->employeeRate, $this->amount($row->employeeAmount)]);
        self::assertSame(['agreement.idcc_0787.overtime_bands', 'from_36'], [$row->explanation->source?->key, $row->explanation->source?->path]);
        self::assertStringContainsString('accord écrit', implode(' ', $row->explanation->notes));
        self::assertSame(['36.26', '2427.73'], [$this->amount($payslip->row('1100')?->employeeAmount), $this->amount($payslip->gross)]);
        $codes = array_map(static fn (PayslipRow $line): string => $line->code, $payslip->rows);
        self::assertSame(['1000', '1101', '1100'], \array_slice($codes, 0, 3), 'The convention’s hours come before the law’s.');

        // Both are overtime: reduction 227,73 × 11,31 % = 25,7563 → 25,76; 14 h × 1,50 = 21,00.
        self::assertSame(['227.73', '-25.76'], [(string) $payslip->row('2910')?->base, $this->amount($payslip->row('2910')?->employeeAmount)]);
        self::assertSame(['14', '-21.00'], [(string) $payslip->row('2920')?->base, $this->amount($payslip->row('2920')?->employerAmount)]);
        // SMIC 1 823,03 + 12,02 × 14 = 1 991,31; (3 × 1 991,31 ÷ 2 427,73 − 1) ÷ 2 = 0,730353; ^1,75 = 0,576998;
        // 0,02 + 0,3781 × 0,576998 = 0,238167 → 0,2382; × 2 427,73 = 578,29.
        self::assertSame(['1991.31', '578.29'], [$this->amount($payslip->generalReduction?->smic), $this->amount($payslip->generalReduction?->amount)]);
        // Exempt: 227,73 − deductible CSG 227,73 × 98,25 % × 6,80 % = 15,21 = 212,52.
        self::assertSame('212.52', $this->amount($payslip->totals->exemptOvertime));
    }

    public function testNothingChangesWithoutTheBands(): void
    {
        // Under 3222 (`bands: legal`) and without agreement, a rubrique 1101 added by hand pays nothing, and 1100 is as before.
        $hours = ['1101' => '4', '1100' => '10'];
        foreach ([$this->payslip($hours, '3222'), $this->payslip($hours, null)] as $payslip) {
            self::assertNull($payslip->row('1101'));
            self::assertSame(['181.32', '2381.32'], [$this->amount($payslip->row('1100')?->employeeAmount), $this->amount($payslip->gross)]);
        }
        self::assertNull($this->control($this->payslip(['1100' => '10'], '3222'), false, '3222'));
    }

    /** @param array<int|string, string> $hours */
    #[DataProvider('controls')]
    public function testTheControlOfTheMonth(array $hours, bool $partTime, ?bool $fault, string $text = ''): void
    {
        $control = $this->control($this->payslip($hours), $partTime);

        self::assertSame($fault, $control['fault'] ?? null, $control['text'] ?? '');
        self::assertStringContainsString($text, str_replace("\u{a0}", ' ', $control['text'] ?? ''));
    }

    /** @return iterable<string, array{0: array<int|string, string>, 1: bool, 2: ?bool, 3?: string}> */
    public static function controls(): iterable
    {
        yield 'no overtime' => [[], false, null];
        yield 'all at the law’s 25 %' => [['1100' => '14'], false, true, 'au moins 16,00 h'];
        yield 'T06 in March' => [['1101' => '12', '1100' => '2'], false, false, '12,00 h au taux de la convention'];
        yield 'two weeks at the law’s rate need eight hours' => [['1101' => '7', '1100' => '5'], false, true, 'au moins 8,00 h'];
        yield 'the 44th hour before the 40th' => [['1101' => '4', '1100' => '2', '1110' => '1'], false, true, 'à partir de la 44e heure'];
        yield 'a full week of 45 h' => [['1101' => '4', '1100' => '4', '1110' => '2'], false, false];
        yield 'March 2026 has six weeks, 24 hours' => [['1101' => '24'], false, false];
        yield 'more than that' => [['1101' => '25'], false, true, 'plus que les 4 premières heures'];
        yield 'overtime of a part-timer' => [['1101' => '4'], true, true, 'heures complémentaires'];
        yield 'a part-timer’s own hours' => [['1120' => '4'], true, null];
        yield 'complementary hours of a full-timer' => [['1120' => '4'], false, true, 'heures supplémentaires'];
    }

    /** @return array{fault: bool, text: string}|null */
    private function control(Payslip $payslip, bool $partTime, string $idcc = '0787'): ?array
    {
        return AgreementOvertime::control($this->terms('2026-03-31', $idcc), $payslip, $partTime, new \DateTimeImmutable('2026-03-01'));
    }

    /** @param array<int|string, string> $hours */
    private function payslip(array $hours, ?string $idcc = '0787'): Payslip
    {
        $day = '2026-03-31';
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2200.00'), BigDecimal::of('3'), new \DateTimeImmutable('2025-09-01'));
        $variables = new PayslipVariables(quantities: array_map(BigDecimal::of(...), $hours));

        return PayslipCalculator::calculate(null === $idcc
            ? new PayslipInput($employee, $variables, self::regulatoryOn($day), self::demoPlan(true), self::establishment(), PayslipYearToDate::none())
            : new PayslipInput($employee, $variables, self::withAgreement($day, $idcc), self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), agreement: $this->terms($day, $idcc), agreementLevel: '0787' === $idcc ? '220' : 'N3E2'));
    }

    private function terms(string $day, string $idcc): AgreementTerms
    {
        return AgreementTerms::at(self::agreement($idcc), self::withAgreement($day, $idcc));
    }

    private function amount(?Money $money): string
    {
        return null === $money ? '' : (string) $money->toDecimal();
    }
}
