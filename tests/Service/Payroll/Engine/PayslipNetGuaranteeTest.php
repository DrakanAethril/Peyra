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
use App\Service\Payroll\Engine\PayslipNetGuarantee;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\SickPayFloor;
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
        $payslip = $this->payslip('2026-04-30', ['1210' => '98', '1221' => '77'], ['1221' => '629.25'], '2026-04-07', floor: new SickPayFloor(15, [['rate' => BigDecimal::of('0.9'), 'hours' => BigDecimal::of('63'), 'days' => 11]]));

        $kept = $payslip->row('1221');
        self::assertNotNull($kept);
        self::assertSame(['77', '17.4721', '603.70'], [(string) $kept->base, (string) $kept->employeeRate, $this->amount($kept->employeeAmount)]);
        self::assertSame('agreement.idcc_0787.sick_pay', $kept->explanation->source?->key);
        $formula = self::plain($kept->explanation->formula);
        foreach (['1 906,74 €', '587,09 €', '1 319,65 €', '603,70 €'] as $amount) {
            self::assertStringContainsString($amount, $formula);
        }
        self::assertSame('Retenu : la garantie du net, 603,70 € ; le maintien légal des mêmes jours donnerait 529,22 €.', self::plain((string) PayslipNetGuarantee::verdict($payslip, self::demoPlan(true))));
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
        // from the 7th (70 h × 15,7249 = 1 100,74, less 671,20 = 429,54), left as it is and out of what is guaranteed. From
        // the 4th to the 6th the net asks for 70,25, the law for 21 h × 15,7249 = 330,22 less 251,70 = 78,52: the law's.
        $payslip = $this->may(new SickPayFloor(6, [['rate' => BigDecimal::of('0.9'), 'hours' => BigDecimal::of('21'), 'days' => 6]]));

        $kept = $payslip->row('1221');
        self::assertSame(['429.54', '78.52'], [$this->amount($payslip->row('1220')?->employeeAmount), $this->amount($kept?->employeeAmount)]);
        self::assertSame('social.sick_pay.employer_complement', $kept?->explanation->source?->key);
        self::assertSame('Retenu : le maintien légal, 78,52 €, plus élevé que la garantie du net (70,25 €) ; la loi est un minimum.', self::plain((string) PayslipNetGuarantee::verdict($payslip, self::demoPlan(true))));
        self::assertSame(['1732.53', '391.77', '584.95', '1340.76', '1418.94', '1340.76', '72.37', '1268.39', '2317.48'], $this->figures($payslip));

        // Without the arrest's dates the days the law pays are unknown: the guarantee alone.
        self::assertSame('70.25', $this->amount($this->may(null)->row('1221')?->employeeAmount));
    }

    public function testTheFloorSharesTheAllowancesByCalendarDays(): void
    {
        // Ten days guaranteed: the law pays none of the first two, 90 % of four (14 h), two thirds of four (28 h), 40,00 a day.
        // 14 × 15,7249 = 220,15 − 160,00 = 60,15; 28 × 11,6481 = 326,15 − 160,00 = 166,15.
        $floor = new SickPayFloor(10, [
            ['rate' => BigDecimal::of('0.9'), 'hours' => BigDecimal::of('14'), 'days' => 4],
            ['rate' => BigDecimal::of('0.66666667'), 'hours' => BigDecimal::of('28'), 'days' => 4],
        ]);

        self::assertSame('226.30', $this->amount($floor->pays(BigDecimal::of('17.4721'), BigDecimal::of('56'), Money::euros('400.00'))['amount']));
        // On no more hours than the payslip carries, each period never below zero.
        self::assertSame('60.15', $this->amount($floor->pays(BigDecimal::of('17.4721'), BigDecimal::of('14'), Money::euros('400.00'))['amount']));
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

    private function may(?SickPayFloor $floor): Payslip
    {
        return $this->payslip('2026-05-31', ['1210' => '91', '1220' => '70', '1221' => '21'], ['1220' => '671.20', '1221' => '251.70'], '2026-04-07', floor: $floor);
    }

    /**
     * @param array<array-key, string> $hours
     * @param array<array-key, string> $allowances
     */
    private function payslip(string $day, array $hours, array $allowances, string $arrest, PayslipAdjustments $adjustments = new PayslipAdjustments(), ?SickPayFloor $floor = null): Payslip
    {
        $employee = new PayslipEmployee('Patrick Desgranges', false, ContractType::Permanent, '151.67', Money::euros('2650.00'), BigDecimal::of('5.1'), new \DateTimeImmutable('2010-02-01'));
        $snapshot = self::withAgreement($day, '0787');
        $variables = new PayslipVariables(
            quantities: array_map(BigDecimal::of(...), $hours),
            amounts: array_map(static fn (string $amount): Money => Money::euros($amount), $allowances),
            sickLeaveFrom: new \DateTimeImmutable($arrest),
            legalSickPay: $floor,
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
