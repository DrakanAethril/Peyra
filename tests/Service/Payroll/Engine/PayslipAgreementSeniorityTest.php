<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The conventional seniority bonus on the payslip (step 9A.6): rubrique 1015 of the standard plan, under IDCC 3222
 * (art. 20, annexe 1 of the agreement of 29 January 2025), in Menuiserie Vasseur's plan (complementary health
 * 28,00 € a side), January 2026, first payslip of the year. Expected amounts: cases 33 to 35 of
 * reference/bulletins_4_3c.py, written from the texts, never read from the engine.
 */
final class PayslipAgreementSeniorityTest extends TestCase
{
    use StandardPlanFixture;

    public function testClaireBonnetTheComplementWithItsContributionsAndNet(): void
    {
        // TAM-N5E3, hired 04/01/2010 (16 years): 255,87 at 15 years; her company bonus 10 % × 2 350,00 = 235,00.
        $payslip = $this->payslip($this->employee('2350.00', '2010-01-04', withholding: '4.1'), 'TAM-N5E3', ['1010' => '10']);

        self::assertSame('235.00', $this->amount($payslip->row('1010')?->employeeAmount));
        $bonus = $payslip->row('1015');
        self::assertNotNull($bonus);
        self::assertSame(['Complément de prime d’ancienneté conventionnelle', '20.87'], [$bonus->label, $this->amount($bonus->employeeAmount)]);
        self::assertStringContainsString('255,87', $bonus->explanation->formula);
        self::assertStringContainsString('235,00', $bonus->explanation->formula);
        self::assertSame('agreement.idcc_3222.seniority_bonus', $bonus->explanation->source?->key);
        self::assertStringContainsString('16 ans', $bonus->explanation->base);

        // Gross 2 350,00 + 235,00 + 20,87 = 2 605,87; employee 573,78; employer 748,67; reduction (RGDU, C 0,1526) 397,66.
        $totals = $payslip->totals;
        self::assertSame('2605.87', $this->amount($payslip->gross));
        self::assertSame('-397.66', $this->amount($payslip->row('2900')?->employerAmount));
        self::assertSame(['573.78', '748.67', '2032.09', '2135.15'], [$this->amount($totals->employeeContributions), $this->amount($totals->employerContributions), $this->amount($totals->netSocial), $this->amount($totals->netTaxable)]);
        // Tax 2 135,15 × 4,1 % = 87,54; net 2 032,09 − 87,54 = 1 944,55; cost 2 605,87 + 748,67 = 3 354,54.
        self::assertSame(['87.54', '1944.55', '3354.54'], [$this->amount($totals->withholdingTax), $this->amount($totals->netPay), $this->amount($totals->employerCost)]);
    }

    public function testWithoutACompanyBonusTheWholeAmount(): void
    {
        // N3E2, hired 01/01/2020 (6 years): 77,96; 2 100,00, withholding rate 2,1 %.
        $payslip = $this->payslip($this->employee('2100.00', '2020-01-01', withholding: '2.1'), 'N3E2');

        $bonus = $payslip->row('1015');
        self::assertSame(['Prime d’ancienneté conventionnelle', '77.96'], [$bonus?->label, $this->amount($bonus?->employeeAmount)]);
        self::assertSame(['2177.96', '484.61', '414.93', '1655.88'], [$this->amount($payslip->gross), $this->amount($payslip->totals->employeeContributions), $this->amount($payslip->totals->employerContributions), $this->amount($payslip->totals->netPay)]);
    }

    public function testAPartTimeContract(): void
    {
        // 104 h, 1 300,00; N2E2 hired 06/01/2020 (6 years): 75,42 × 104 ÷ 151,67 = 51,72.
        $payslip = $this->payslip($this->employee('1300.00', '2020-01-06', '104', withholding: '0'), 'N2E2');

        self::assertSame('51.72', $this->amount($payslip->row('1015')?->employeeAmount));
        self::assertStringContainsString('104,00', (string) $payslip->row('1015')?->explanation->formula);
        self::assertSame(['1351.72', '312.42', '166.64', '1039.30'], [$this->amount($payslip->gross), $this->amount($payslip->totals->employeeContributions), $this->amount($payslip->totals->employerContributions), $this->amount($payslip->totals->netPay)]);
    }

    public function testNoLineWhenTheCompanyBonusCoversItOrBeforeThreeYears(): void
    {
        // N3E2 at 15 years, 194,88, against 10 % of 2 100,00 = 210,00.
        self::assertNull($this->payslip($this->employee('2100.00', '2010-01-04'), 'N3E2', ['1010' => '10'])->row('1015'));
        // Hired 15/02/2023: 2 years and 11 months on 31/01/2026.
        self::assertNull($this->payslip($this->employee('2100.00', '2023-02-15'), 'N3E2')->row('1015'));
    }

    public function testTheComplementReadsTheCompanyBonusAsThePayslipPaysIt(): void
    {
        // 1010 forced at 250,00: 255,87 − 250,00 = 5,87.
        $payslip = $this->payslip($this->employee('2350.00', '2010-01-04'), 'TAM-N5E3', ['1010' => '10'], new PayslipAdjustments(forced: ['1010' => new PayslipForcing(employeeAmount: Money::euros('250.00'))]));

        self::assertSame(['250.00', '5.87'], [$this->amount($payslip->row('1010')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
    }

    public function testADossierWithoutAgreementCalculatesAsBefore(): void
    {
        $employee = $this->employee('2350.00', '2010-01-04', withholding: '4.1');
        $variables = new PayslipVariables(rates: ['1010' => BigDecimal::of('10')]);
        // The plan of a dossier without agreement, and the same with the conventional rubriques (added by hand).
        $before = PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn('2026-01-31'), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));
        $after = PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn('2026-01-31'), self::demoPlan(true), self::establishment(), PayslipYearToDate::none()));

        self::assertNull($after->row('1015'));
        self::assertSame(self::lines($before), self::lines($after));
        self::assertSame('2585.00', $this->amount($after->gross));
    }

    /** @return list<string> each line's code and amounts */
    private static function lines(Payslip $payslip): array
    {
        return array_map(static fn (PayslipRow $row): string => $row->code.' '.$row->employeeAmount->toDecimal().' '.$row->employerAmount?->toDecimal(), $payslip->rows);
    }

    private function employee(string $salary, string $hiredOn, string $hours = '151.67', ?string $withholding = null): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::Permanent, $hours, Money::euros($salary), null === $withholding ? null : BigDecimal::of($withholding), new \DateTimeImmutable($hiredOn));
    }

    /** @param array<array-key, string> $rates the rubrique's code (a numeric key) and its rate */
    private function payslip(PayslipEmployee $employee, string $level, array $rates = [], ?PayslipAdjustments $adjustments = null): Payslip
    {
        $snapshot = self::withAgreement('2026-01-31');
        $agreement = AgreementTerms::at(self::agreement(), $snapshot);

        return PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(rates: array_map(BigDecimal::of(...), $rates)), $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), $agreement, $level));
    }

    private static function agreement(): CollectiveAgreement
    {
        return CollectiveAgreement::fromDefinition(AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml'), new \DateTimeImmutable('2026-12-06 10:00'));
    }

    /** The millésimes' values in force on that day and the agreement's clauses, as app:regulatory:sync installs them. */
    private static function withAgreement(string $day): RegulatorySnapshot
    {
        $date = new \DateTimeImmutable($day);
        $millesimes = self::regulatoryOn($day);
        $values = [];
        foreach ($millesimes->keys() as $key) {
            $values[$key] = $millesimes->value($key);
        }
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml');
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($values[$value->key]) || $values[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $values[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), new \DateTimeImmutable('2026-12-06 10:00'));
            }
        }

        return new RegulatorySnapshot($date, $values);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
