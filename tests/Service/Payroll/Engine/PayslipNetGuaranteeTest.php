<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The sick pay that guarantees the net (step 9B.4) under IDCC 787, art. 7.3 (read again on 22/12/2026): « l'indemnité nette
 * sera calculée pour compléter, à compter du quatrième jour calendaire d'absence, les indemnités journalières de la
 * sécurité sociale jusqu'à concurrence du salaire net qu'aurait perçu l'intéressé s'il avait travaillé pendant la même
 * période ». T07 of the case Trois Rivières: 2 650,00, hired on 01/02/2010 (seniority bonus 164,43), PAS 5,1 %, on
 * Menuiserie Vasseur's plan (complementary health 28,00 € a side), first payslip of the year. Expected amounts:
 * reference/bulletins_787.py, written from the texts, which tries every cent and never reads the engine.
 */
final class PayslipNetGuaranteeTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testT07InApril(): void
    {
        // 07-24/04/2026: 98 h absent, the waiting days 7 to 9 (21 h) unpaid, 77 h guaranteed; IJSS 15 × 41,95 = 629,25, net of
        // 39,01 and 3,15: 587,09. The month with 21 h of absence alone nets 1 906,74: 1 319,65 to reach, by 603,70 gross -
        // 100 % of the gross less the gross IJSS would have paid 716,10.
        $payslip = $this->payslip('2026-04-30', ['1210' => '98', '1221' => '77'], ['1221' => '629.25'], '2026-04-07');

        $kept = $payslip->row('1221');
        self::assertNotNull($kept);
        self::assertSame(['77', '17.4721', '603.70'], [(string) $kept->base, (string) $kept->employeeRate, $this->amount($kept->employeeAmount)]);
        self::assertSame('agreement.idcc_0787.sick_pay', $kept->explanation->source?->key);
        $formula = self::plain($kept->explanation->formula);
        foreach (['1 906,74 €', '587,09 €', '1 319,65 €', '603,70 €'] as $amount) {
            self::assertStringContainsString($amount, $formula);
        }
        self::assertStringContainsString('39,01 €', self::plain(implode(' ', $kept->explanation->notes)));
        self::assertSame(['-1712.27', '164.43'], [$this->amount($payslip->row('1210')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
        self::assertSame(['1705.86', '386.21', '577.21', '1319.65', '1397.07', '1319.65', '71.25', '1248.40', '2283.07'], $this->figures($payslip));
    }

    public function testAKnownNetIsFoundAgain(): void
    {
        // The daily allowances not entered yet: the net to reach is that of the 77 h worked, whose gross is their salary
        // (1 345,35), to the cent the lines round.
        $guaranteed = $this->payslip('2026-04-30', ['1210' => '98', '1221' => '77'], [], '2026-04-07');
        $worked = $this->payslip('2026-04-30', ['1210' => '21'], [], '2026-04-07');

        self::assertSame('1906.74', $this->amount($worked->totals->netBeforeTax));
        self::assertSame(['1345.36', '1906.74'], [$this->amount($guaranteed->row('1221')?->employeeAmount), $this->amount($guaranteed->totals->netBeforeTax)]);
    }

    public function testAllowancesThatCoverTheNetLeaveNothingToAdd(): void
    {
        $payslip = $this->payslip('2026-04-30', ['1210' => '98', '1221' => '77'], ['1221' => '1500.00'], '2026-04-07');

        self::assertSame('0.00', $this->amount($payslip->row('1221')?->employeeAmount));
        self::assertStringContainsString('déjà atteint sans complément', (string) $payslip->row('1221')?->explanation->formula);
        self::assertSame('841.75', $this->amount($payslip->totals->netBeforeTax));
    }

    public function testAMonthTheLawTakesOver(): void
    {
        // Arrest from 07/04 to 22/05/2026: the guarantee ends on its 30th day, 06/05 (21 h, IJSS 251,70); the law pays 90 %
        // from the 7th (70 h × 15,7249 = 1 100,74, less 671,20 = 429,54), left as it is and out of what is guaranteed.
        $payslip = $this->payslip('2026-05-31', ['1210' => '91', '1220' => '70', '1221' => '21'], ['1220' => '671.20', '1221' => '251.70'], '2026-04-07');

        self::assertSame(['429.54', '70.25'], [$this->amount($payslip->row('1220')?->employeeAmount), $this->amount($payslip->row('1221')?->employeeAmount)]);
        self::assertSame(['1724.26', '390.05', '582.43', '1334.21', '1412.15', '1334.21', '72.02', '1262.19', '2306.69'], $this->figures($payslip));
    }

    public function testALineForcedByHandStaysAsWritten(): void
    {
        $payslip = $this->payslip('2026-04-30', ['1210' => '98', '1221' => '77'], ['1221' => '629.25'], '2026-04-07', new PayslipAdjustments(forced: ['1221' => new PayslipForcing(employeeAmount: Money::euros('716.10'))]));

        self::assertSame(['716.10', '1818.26'], [$this->amount($payslip->row('1221')?->employeeAmount), $this->amount($payslip->gross)]);
    }

    public function testTheLawAloneIsNotTouched(): void
    {
        // 63 h × 15,7249 = 990,67, less 461,45 = 529,22: what the case works out for the law.
        $payslip = $this->payslip('2026-04-30', ['1210' => '98', '1220' => '63'], ['1220' => '461.45'], '2026-04-07');

        self::assertSame('529.22', $this->amount($payslip->row('1220')?->employeeAmount));
    }

    /**
     * @param array<array-key, string> $hours
     * @param array<array-key, string> $allowances
     */
    private function payslip(string $day, array $hours, array $allowances, string $arrest, PayslipAdjustments $adjustments = new PayslipAdjustments()): Payslip
    {
        $employee = new PayslipEmployee('Patrick Desgranges', false, ContractType::Permanent, '151.67', Money::euros('2650.00'), BigDecimal::of('5.1'), new \DateTimeImmutable('2010-02-01'));
        $snapshot = self::withAgreement($day, '0787');
        $variables = new PayslipVariables(
            quantities: array_map(BigDecimal::of(...), $hours),
            amounts: array_map(static fn (string $amount): Money => Money::euros($amount), $allowances),
            sickLeaveFrom: new \DateTimeImmutable($arrest),
        );

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments, AgreementTerms::at(self::agreement('0787'), $snapshot), '280', 'employees'));
    }

    /** @return list<string> gross, employee's and employer's contributions, net social, net taxable, net before tax, tax, net paid, cost */
    private function figures(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$payslip->gross, $totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->netBeforeTax, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    /** The text with its narrow and non-breaking spaces read as spaces. */
    private static function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
