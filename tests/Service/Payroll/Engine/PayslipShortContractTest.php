<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\ShortContractAllowance;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The withholding tax of a fixed-term contract of two months at most, no rate sent (step 14.1; CGI art. 204 H, III, 1, d;
 * BOI-IR-PAS-20-20-30-10, § 230 to 290; BOI-BAREME-000037, IV): half the net taxable minimum wage comes off the base, the monthly
 * grid is read on what is left and its rate applied to it.
 *
 * A gross pay of 3 200,00, worked out by hand: old age 220,80 + 12,80, Agirc-Arrco 100,80 + 27,52; CSG base 3 200 × 98,25 % + 28,00 =
 * 3 172,00: 215,70 + 76,13 + 15,86; health 28,00: 697,61. Net taxable 3 200,00 − 697,61 + 76,13 + 15,86 + 28,00 = 2 622,38.
 */
final class PayslipShortContractTest extends TestCase
{
    use StandardPlanFixture;

    /** 01/06 to 31/07/2026, two months to the day: 2 622,38 − 766 = 1 856,38, 2,1 % (1 807 to 1 928) = 38,98398. Without it, 5,3 %: 138,99. */
    public function testTwoMonthsToTheDay(): void
    {
        $totals = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-07-31'))->totals;

        self::assertSame(['2622.38', '766.00', '1856.38', '2.1', '38.98'], [$this->amount($totals->netTaxable), $this->amount($totals->withholdingAllowance), $this->amount($totals->withholdingBase()), (string) $totals->withholdingRate, $this->amount($totals->withholdingTax)]);
        self::assertTrue($totals->neutralRate);
        // 3 200,00 − 697,61 = 2 502,39 before tax.
        self::assertSame(['2502.39', '2463.41'], [$this->amount($totals->netBeforeTax), $this->amount($totals->netPay)]);
    }

    /** One day more: the whole net taxable, as for any contract. */
    public function testTwoMonthsAndADay(): void
    {
        $totals = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-08-01'))->totals;

        self::assertNull($totals->withholdingAllowance);
        self::assertSame(['2622.38', '5.3', '138.99', '2363.40'], [$this->amount($totals->withholdingBase()), (string) $totals->withholdingRate, $this->amount($totals->withholdingTax), $this->amount($totals->netPay)]);
    }

    /** A rate sent is applied to the whole net taxable, nought included. */
    public function testARateSentLeavesTheAllowanceOut(): void
    {
        foreach (['2.1' => '55.07', '0' => '0.00'] as $rate => $tax) {
            $totals = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-07-31', rate: (string) $rate))->totals;
            self::assertNull($totals->withholdingAllowance);
            self::assertSame(['2622.38', $tax], [$this->amount($totals->withholdingBase()), $this->amount($totals->withholdingTax)]);
        }
    }

    /**
     * Ten days of a month at 1 900,00: the allowance takes the base down to nought, never below.
     * Gross 1 900,00 ÷ 30 × 10 = 633,33: far under 766.
     */
    public function testABaseBelowTheAllowance(): void
    {
        $payslip = $this->payslip('2026-06-30', $this->employee('2026-06-21', '2026-08-20', '1900.00'));
        $totals = $payslip->totals;

        self::assertTrue($totals->netTaxable->isPositive());
        self::assertTrue($totals->netTaxable->compareTo(Money::euros('766.00')) < 0);
        self::assertSame([$this->amount($totals->netTaxable), '0.00', '0.00'], [$this->amount($totals->withholdingAllowance), $this->amount($totals->withholdingBase()), $this->amount($totals->withholdingTax)]);
        self::assertSame('0.00', (string) $payslip->row('4200')?->base?->toScale(2));
    }

    /** May then June 2026: 748 € until 31/05, 766 € from 01/06. 1 874,38 × 2,1 % = 39,36198 ; 1 856,38 × 2,1 % = 38,98398. */
    public function testTheMonthTheAllowanceChanges(): void
    {
        $employee = $this->employee('2026-05-01', '2026-06-30');
        foreach (['2026-05-31' => ['748.00', '1874.38', '39.36'], '2026-06-30' => ['766.00', '1856.38', '38.98']] as $day => $expected) {
            $totals = $this->payslip($day, $employee)->totals;
            self::assertSame($expected, [$this->amount($totals->withholdingAllowance), $this->amount($totals->withholdingBase()), $this->amount($totals->withholdingTax)], $day);
        }
        self::assertSame('739', (string) self::regulatoryOn('2025-01-31')->decimal(ShortContractAllowance::KEY));
        self::assertSame('748', (string) self::regulatoryOn('2026-01-31')->decimal(ShortContractAllowance::KEY));
    }

    /**
     * What the contract says and which months the allowance covers, the BOFiP's own examples among them (§ 250 and 290).
     *
     * @return iterable<string, array{string, string, ?string, ?string, array<string, bool>}> hired, ends, initial term, last day, by month
     */
    public static function contracts(): iterable
    {
        yield '15 janvier au 14 mars inclus' => ['2026-01-15', '2026-03-14', null, null, ['2026-01' => true, '2026-02' => true, '2026-03' => true]];
        yield '15 janvier au 15 mars' => ['2026-01-15', '2026-03-15', null, null, ['2026-01' => false, '2026-02' => false, '2026-03' => false]];
        yield 'à cheval sur trois mois civils (§ 290, exemple 1)' => ['2026-06-25', '2026-08-20', null, null, ['2026-06' => true, '2026-07' => true, '2026-08' => true]];
        yield 'terme imprécis, un mois au moins, fini le 15 du troisième mois (§ 290, exemple 2)' => ['2026-06-25', '2026-08-15', '2026-07-24', null, ['2026-06' => true, '2026-07' => true, '2026-08' => true]];
        yield 'terme imprécis, fini le 31 du troisième mois' => ['2026-06-25', '2026-08-31', '2026-07-24', null, ['2026-06' => true, '2026-07' => true, '2026-08' => false]];
        yield 'terme imprécis, fini le 15 du quatrième mois' => ['2026-06-25', '2026-09-15', '2026-07-24', null, ['2026-06' => true, '2026-07' => true, '2026-08' => false, '2026-09' => false]];
        yield 'terme imprécis, trois mois au moins' => ['2026-06-25', '2026-10-31', '2026-09-24', null, ['2026-06' => false, '2026-07' => false]];
        yield 'deux semaines prolongées jusqu’au 15 juillet (§ 250)' => ['2026-06-10', '2026-07-15', '2026-06-23', null, ['2026-06' => true, '2026-07' => true]];
        yield 'renouvelé au-delà de deux mois' => ['2026-06-01', '2026-09-30', '2026-07-31', null, ['2026-06' => true, '2026-07' => true, '2026-08' => false, '2026-09' => false]];
        yield 'quatre mois rompus au bout d’un : le terme initial compte' => ['2026-06-01', '2026-09-30', null, '2026-06-30', ['2026-06' => false]];
        yield 'resté après son terme, sans sortie ni prolongation saisies' => ['2026-06-01', '2026-07-31', null, null, ['2026-06' => true, '2026-07' => true, '2026-08' => false, '2026-09' => false]];
        yield 'deux mois rompus au bout d’un et demi' => ['2026-06-10', '2026-08-09', null, '2026-07-20', ['2026-06' => true, '2026-07' => true]];
        yield 'du 31 juillet au 30 septembre' => ['2026-07-31', '2026-09-30', null, null, ['2026-07' => true, '2026-08' => true, '2026-09' => true]];
        yield 'du 30 novembre au 29 janvier' => ['2026-11-30', '2027-01-29', null, null, ['2026-11' => true, '2026-12' => true, '2027-01' => true]];
        yield 'du 30 novembre au 30 janvier' => ['2026-11-30', '2027-01-30', null, null, ['2026-11' => false, '2026-12' => false, '2027-01' => false]];
        yield 'du 31 décembre au 29 février' => ['2027-12-31', '2028-02-29', null, null, ['2027-12' => true, '2028-02' => true]];
        yield 'fini le dernier jour de février, faute de 30' => ['2025-12-30', '2026-02-28', null, null, ['2025-12' => true, '2026-01' => true, '2026-02' => true]];
        yield 'du 31 décembre au 1er mars' => ['2025-12-31', '2026-03-01', null, null, ['2025-12' => false]];
    }

    /** @param array<string, bool> $months */
    #[DataProvider('contracts')]
    public function testWhichContractsAndWhichMonths(string $hiredOn, string $endsOn, ?string $initialTerm, ?string $leavesOn, array $months): void
    {
        $employee = $this->employee($hiredOn, $endsOn, initialTerm: $initialTerm, leavesOn: $leavesOn);
        foreach ($months as $month => $covered) {
            self::assertSame($covered, ShortContractAllowance::covers($employee, new \DateTimeImmutable($month.'-01')->modify('last day of this month')), $month);
        }
    }

    /** Neither a permanent contract nor an apprenticeship, and nothing without the days of the contract. */
    public function testOnlyAFixedTermContract(): void
    {
        $day = new \DateTimeImmutable('2026-06-30');
        foreach ([ContractType::Permanent, ContractType::Apprenticeship] as $type) {
            self::assertFalse(ShortContractAllowance::covers(new PayslipEmployee('Salarié', false, $type, '151.67', Money::euros('3200.00'), hiredOn: new \DateTimeImmutable('2026-06-01'), contractEndsOn: new \DateTimeImmutable('2026-07-31')), $day));
        }
        self::assertFalse(ShortContractAllowance::covers(new PayslipEmployee('Salarié', false, ContractType::FixedTerm, '151.67', Money::euros('3200.00')), $day));
    }

    /** The payslip says what it took off and why; the months after the first two say why nothing is. */
    public function testThePayslipExplainsIt(): void
    {
        $row = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-07-31'))->row('4200');
        self::assertNotNull($row);
        self::assertSame('1856.38', (string) $row->base);
        self::assertSame('Net imposable du mois : 2 622,38 €, moins l’abattement des contrats courts, 766,00 € : 1 856,38 €.', str_replace(["\u{a0}", "\u{202f}"], ' ', $row->explanation->base));
        self::assertStringContainsString('BOI-IR-PAS-20-20-30-10', implode(' ', $row->explanation->notes));

        $after = $this->payslip('2026-08-31', $this->employee('2026-06-01', '2026-09-30', initialTerm: '2026-07-31'))->row('4200');
        self::assertSame('2622.38', (string) $after?->base);
        self::assertStringContainsString('deux premiers mois', implode(' ', $after->explanation->notes ?? []));
    }

    /** Values that do not know the rule: no error, the amounts of before, and the payslip says it. */
    public function testValuesThatDoNotKnowTheRule(): void
    {
        $regulatory = self::regulatoryOn('2026-07-31');
        $before = new RegulatorySnapshot($regulatory->day, array_diff_key(array_combine($regulatory->keys(), array_map($regulatory->value(...), $regulatory->keys())), [ShortContractAllowance::KEY => true]));
        $payslip = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-07-31'), $before);

        self::assertNull($payslip->totals->withholdingAllowance);
        self::assertSame(['2622.38', '5.3', '138.99'], [$this->amount($payslip->totals->withholdingBase()), (string) $payslip->totals->withholdingRate, $this->amount($payslip->totals->withholdingTax)]);
        self::assertStringContainsString('ne connaissent pas', implode(' ', $payslip->row('4200')->explanation->notes ?? []));
    }

    /** Frozen, the allowance is read back; a payslip frozen before the rule has none and keeps its amounts. */
    public function testAValidatedPayslipIsReadAsItWasFrozen(): void
    {
        $payslip = $this->payslip('2026-07-31', $this->employee('2026-06-01', '2026-07-31'));
        $frozen = json_decode((string) json_encode(PayslipSnapshot::toArray($payslip, PayslipYearToDate::none())), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($frozen);
        self::assertSame('766.00', $this->amount(PayslipSnapshot::fromArray($frozen)->totals->withholdingAllowance));

        self::assertIsArray($frozen['totals']);
        unset($frozen['totals']['withholdingAllowance']);
        $earlier = PayslipSnapshot::fromArray($frozen)->totals;
        self::assertNull($earlier->withholdingAllowance);
        self::assertSame(['2622.38', '38.98'], [$this->amount($earlier->withholdingBase()), $this->amount($earlier->withholdingTax)]);
    }

    private function employee(string $hiredOn, string $endsOn, string $salary = '3200.00', ?string $rate = null, ?string $initialTerm = null, ?string $leavesOn = null): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::FixedTerm, '151.67', Money::euros($salary), null === $rate ? null : BigDecimal::of($rate), new \DateTimeImmutable($hiredOn), null === $leavesOn ? null : new \DateTimeImmutable($leavesOn), contractEndsOn: new \DateTimeImmutable($endsOn), contractInitialTerm: null === $initialTerm ? null : new \DateTimeImmutable($initialTerm));
    }

    private function payslip(string $day, PayslipEmployee $employee, ?RegulatorySnapshot $regulatory = null): Payslip
    {
        return PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(), $regulatory ?? self::regulatoryOn($day), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
