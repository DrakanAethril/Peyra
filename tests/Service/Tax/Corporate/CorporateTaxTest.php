<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Corporate;

use App\Service\Tax\Corporate\CorporateTaxCalculator;
use App\Service\Tax\Corporate\CorporateTaxForms;
use App\Service\Tax\Corporate\CorporateTaxRounding;
use App\Service\Tax\Corporate\CorporateTaxRules;
use App\Service\Tax\Corporate\CorporateTaxSchedule;
use App\Service\Tax\Corporate\TaxInstalment;
use App\Service\Tax\Corporate\TaxResultCalculator;
use App\Tests\Service\Tax\Vat\VatFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The corporate tax's pure rules on the millésimes of the repository, every expected figure worked out by
 * hand: the 2058-A's totals and results, the deficits' ceiling, the 2058-C, the tax at the reduced and
 * normal rates, the instalments and the balance's due date, the rounding to the euro.
 */
final class CorporateTaxTest extends TestCase
{
    use VatFixture;

    public function testTheFormsAndRulesOfBothMillesimes(): void
    {
        foreach (['2025-12-31', '2026-12-31'] as $day) {
            $forms = CorporateTaxForms::of(self::regulatoryOn($day));
            self::assertSame('WR', $forms->reintegrationsTotal->code);
            self::assertSame('XH', $forms->deductionsTotal->code);
            self::assertSame('XN', $forms->result['taxable']->code);
            self::assertSame('K4', $forms->losses['carried_forward']->code);
            self::assertSame(['695', '696'], $forms->line('I7')?->accounts);
            self::assertSame('profit', $forms->line('WA')?->books);
            self::assertSame(['WD', 'WE', 'WF', 'WG'], $forms->line('XE')?->sum);
            self::assertSame('0F', $forms->originsTotal->code);
            $rules = self::rules($day);
            self::assertSame('0.25', (string) $rules->normalRate);
            self::assertSame('0.15', (string) $rules->reducedRate);
            self::assertSame(42500, $rules->reducedProfitCeiling);
            self::assertSame(10000000, $rules->turnoverCeiling);
            self::assertSame(3000, $rules->noInstalmentBelow);
            self::assertSame(1000000, $rules->lossCeiling);
            self::assertSame('0.50', (string) $rules->lossExcessShare);
        }
    }

    public function testTheFiscalResultFromTheAccountingProfit(): void
    {
        $forms = CorporateTaxForms::of(self::regulatoryOn('2026-12-31'));
        // Total I = 30 000 (WA) + 1 200 (XE: the vehicles tax) + 500 (XW: a fine) + 7 000 (I7) + 300 (WQ) = 39 000.
        $result = TaxResultCalculator::compute($forms, self::rules('2026-12-31'), ['WA' => 30000, 'WG' => 1200, 'WJ' => 500, 'I7' => 7000, 'WQ' => 300, 'XG' => 1000], 10000);

        self::assertSame(1200, $result->value('XE'));
        self::assertSame(500, $result->value('XW'));
        self::assertSame(39000, $result->value('WR'));
        self::assertSame(1000, $result->value('XH'));
        self::assertSame(38000, $result->value('XI'));
        self::assertSame(0, $result->value('XJ'));
        self::assertSame(10000, $result->value('XL'), 'Under the ceiling, every deficit carried is imputed.');
        self::assertSame(28000, $result->taxableProfit());
        self::assertSame(0, $result->value('XO'));
        self::assertSame(10000, $result->loss('carried_forward'));
        self::assertSame(10000, $result->loss('imputed'));
        self::assertSame(0, $result->loss('remaining'));
        self::assertSame(0, $result->loss('total'));
    }

    public function testALossIsCarriedForward(): void
    {
        $forms = CorporateTaxForms::of(self::regulatoryOn('2026-12-31'));
        // Total I = 200 (a fine), Total II = 5 000 (the accounting loss): a deficit of 4 800.
        $result = TaxResultCalculator::compute($forms, self::rules('2026-12-31'), ['WS' => 5000, 'WJ' => 200], 3000);

        self::assertSame(200, $result->value('WR'));
        self::assertSame(5000, $result->value('XH'));
        self::assertSame(0, $result->value('XI'));
        self::assertSame(4800, $result->value('XJ'));
        self::assertSame(0, $result->value('XL'));
        self::assertSame(0, $result->taxableProfit());
        self::assertSame(4800, $result->value('XO'));
        self::assertSame(3000, $result->value('K6'));
        self::assertSame(4800, $result->value('YJ'));
        self::assertSame(7800, $result->value('YK'));
    }

    public function testTheDeficitsCeiling(): void
    {
        $rules = self::rules('2026-12-31');
        // 1 000 000 + 50 % × (1 500 000 − 1 000 000) = 1 250 000 (the BOFiP's example).
        self::assertSame(1250000, TaxResultCalculator::imputable(1500000, 2000000, $rules));
        self::assertSame(400000, TaxResultCalculator::imputable(1500000, 400000, $rules), 'Never more than the deficits.');
        self::assertSame(800000, TaxResultCalculator::imputable(800000, 2000000, $rules), 'Under the ceiling, the whole profit.');
        // 1 000 000 + 50 % × 1 = 1 000 000,50, rounded to 1 000 001.
        self::assertSame(1000001, TaxResultCalculator::imputable(1000001, 2000000, $rules));
        self::assertSame(0, TaxResultCalculator::imputable(0, 2000000, $rules));
    }

    public function testTheAllocationOfThePreviousResult(): void
    {
        $forms = CorporateTaxForms::of(self::regulatoryOn('2026-12-31'));
        // Origins 2 000 + 36 425 = 38 425; allocations 1 000 + 15 000 + 20 000 + 2 425 = 38 425.
        $result = TaxResultCalculator::compute($forms, self::rules('2026-12-31'), ['0C' => 2000, '0D' => 36425, 'ZB' => 1000, 'ZD' => 15000, 'ZE' => 20000, 'ZG' => 2425], 0);

        self::assertSame(38425, $result->value('0F'));
        self::assertSame(38425, $result->value('ZH'));
        self::assertTrue($result->allocationBalances());
        self::assertFalse(TaxResultCalculator::compute($forms, self::rules('2026-12-31'), ['0D' => 100, 'ZE' => 90], 0)->allocationBalances());
    }

    public function testTheTaxAtTheReducedAndNormalRates(): void
    {
        $rules = self::rules('2026-12-31');

        // 40 377 × 15 % = 6 056,55, rounded to 6 057.
        $small = CorporateTaxCalculator::compute($rules, 40377, 12, 1200000, true);
        self::assertTrue($small->reducedRateApplies);
        self::assertSame(40377, $small->reducedBase);
        self::assertSame(0, $small->normalBase);
        self::assertSame('6056.55', (string) $small->reducedTax->toScale(2));
        self::assertSame(6057, $small->tax);

        // 42 500 × 15 % = 6 375 ; 57 500 × 25 % = 14 375 ; 20 750.
        $both = CorporateTaxCalculator::compute($rules, 100000, 12, 1200000, true);
        self::assertSame(42500, $both->reducedBase);
        self::assertSame(57500, $both->normalBase);
        self::assertSame(20750, $both->tax);

        $notOwned = CorporateTaxCalculator::compute($rules, 100000, 12, 1200000, false);
        self::assertFalse($notOwned->reducedRateApplies);
        self::assertSame(25000, $notOwned->tax);
        self::assertCount(1, $notOwned->reasons);

        $big = CorporateTaxCalculator::compute($rules, 100000, 12, 10000001, true);
        self::assertFalse($big->reducedRateApplies);
        self::assertSame(25000, $big->tax);

        // Six months: the ceiling is 21 250 and the turnover 4 000 000 counts for 8 000 000 a year;
        // 21 250 × 15 % = 3 187,50 ; 8 750 × 25 % = 2 187,50 ; 5 375.
        $half = CorporateTaxCalculator::compute($rules, 30000, 6, 4000000, true);
        self::assertSame(21250, $half->reducedCeiling);
        self::assertSame(8000000, $half->annualTurnover);
        self::assertSame(5375, $half->tax);
        self::assertFalse(CorporateTaxCalculator::compute($rules, 30000, 6, 5000001, true)->reducedRateApplies, '10 000 002 a year.');

        // 10 010 × 15 % = 1 501,50: half a euro counts for one.
        self::assertSame(1502, CorporateTaxCalculator::compute($rules, 10010, 12, 0, true)->tax);
        self::assertSame(0, CorporateTaxCalculator::compute($rules, -5000, 12, 0, true)->tax, 'No tax on a deficit.');
    }

    public function testTheExercisesMonths(): void
    {
        self::assertSame(12, CorporateTaxCalculator::months(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31')));
        self::assertSame(12, CorporateTaxCalculator::months(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2027-06-30')));
        self::assertSame(6, CorporateTaxCalculator::months(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-06-30')));
        self::assertSame(21, CorporateTaxCalculator::months(new \DateTimeImmutable('2026-04-15'), new \DateTimeImmutable('2027-12-31')));
    }

    public function testTheInstalments(): void
    {
        $rules = self::rules('2026-12-31');
        $year = static fn (?int $reference, ?int $before = null): array => array_map(
            static fn (TaxInstalment $i): array => [$i->dueOn->format('Y-m-d'), $i->amount],
            CorporateTaxSchedule::instalments($rules, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), $reference, $before),
        );

        // 6 525 ÷ 4 = 1 631,25, rounded to 1 631 (the demonstration's tax of 2025); Sunday 15/03/2026 is carried to Monday 16/03.
        self::assertSame([['2026-03-16', 1631], ['2026-06-15', 1631], ['2026-09-15', 1631], ['2026-12-15', 1631]], $year(6525));
        // The first on the year before last (8 000 ÷ 4 = 2 000), the second brings the first two to 10 000 ÷ 2 = 5 000.
        self::assertSame([['2026-03-16', 2000], ['2026-06-15', 3000], ['2026-09-15', 2500], ['2026-12-15', 2500]], $year(10000, 8000));
        self::assertSame([], $year(2999), 'Under 3 000 €, no instalment.');
        self::assertSame([['2026-03-16', 750], ['2026-06-15', 750], ['2026-09-15', 750], ['2026-12-15', 750]], $year(3000));
        self::assertSame([], $year(null), 'No tax of reference: nothing to work out.');

        $shifted = CorporateTaxSchedule::dueDates($rules, new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2027-06-30'));
        self::assertSame(['2026-09-15', '2026-12-15', '2027-03-15', '2027-06-15'], array_map(static fn (\DateTimeImmutable $d): string => $d->format('Y-m-d'), $shifted));
    }

    public function testTheBalancesDueDate(): void
    {
        $rules = self::rules('2026-12-31');
        // Saturday 15/05/2027 is carried past Whit Monday 17/05 to Tuesday 18/05.
        self::assertSame('2027-05-18', CorporateTaxSchedule::balanceDueOn($rules, new \DateTimeImmutable('2026-12-31'))->format('Y-m-d'));
        self::assertSame('2027-10-15', CorporateTaxSchedule::balanceDueOn($rules, new \DateTimeImmutable('2027-06-30'))->format('Y-m-d'));
        self::assertSame('2027-01-15', CorporateTaxSchedule::balanceDueOn($rules, new \DateTimeImmutable('2026-09-30'))->format('Y-m-d'));
    }

    public function testTheRoundingToTheEuro(): void
    {
        self::assertSame(2, CorporateTaxRounding::euros(150));
        self::assertSame(1, CorporateTaxRounding::euros(149));
        self::assertSame(-2, CorporateTaxRounding::euros(-150));
        self::assertSame(36425, CorporateTaxRounding::euros(3642500));
        self::assertSame(1, CorporateTaxRounding::whole(BigDecimal::of('0.5')));
        self::assertSame(0, CorporateTaxRounding::whole(BigDecimal::of('0.49')));
    }

    private static function rules(string $day): CorporateTaxRules
    {
        return CorporateTaxRules::of(self::regulatoryOn($day));
    }
}
