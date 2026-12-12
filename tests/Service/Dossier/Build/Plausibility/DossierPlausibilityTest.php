<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Plausibility;

use App\Enum\Dossier\PlausibilityLevel;
use App\Service\Dossier\Build\Plausibility\DossierPlausibility;
use App\Service\Dossier\Build\Plausibility\PlausibilityFacts;
use App\Service\Dossier\Build\Plausibility\PlausibilityStock;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The plausibility report of the conception (§ 17.4.4), one signal at a time, on figures written by hand: each
 * threshold is tried on both sides, and a report that has nothing to say says nothing.
 */
final class DossierPlausibilityTest extends TestCase
{
    public function testNothingToSayWhenTheFiguresHoldTheScenario(): void
    {
        $facts = new PlausibilityFacts(
            revenue: ['2026-01' => self::m('8000')],
            purchases: ['2026-01' => self::m('3000')],
            payroll: ['2026-01' => self::m('2500')],
            coveredMonths: ['2026-01'],
            targets: ['2026-01' => ['revenue' => self::m('8000'), 'purchases' => self::m('3000'), 'payroll' => self::m('2500'), 'cash' => []]],
        );

        self::assertSame([], DossierPlausibility::report($facts)->signals);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}> */
    public static function monthGaps(): iterable
    {
        // The target is 8 000,00: 10 % is 800,00, a gap of exactly that is tolerated.
        yield 'revenue at -11,25 %' => ['scenario.revenue_gap', 'revenue', '7100.00', true];
        yield 'revenue at -10 %' => ['scenario.revenue_gap', 'revenue', '7200.00', false];
        yield 'revenue at +10,01 %' => ['scenario.revenue_gap', 'revenue', '8800.80', true];
        yield 'purchases at +15 %' => ['scenario.purchases_gap', 'purchases', '9200.00', true];
        yield 'purchases at -5 %' => ['scenario.purchases_gap', 'purchases', '7600.00', false];
        yield 'payroll at -20 %' => ['scenario.payroll_gap', 'payroll', '6400.00', true];
        yield 'payroll on target' => ['scenario.payroll_gap', 'payroll', '8000.00', false];
    }

    #[DataProvider('monthGaps')]
    public function testAMonthBeyondTenPercentOfItsTargetIsPointedAt(string $code, string $what, string $actual, bool $flagged): void
    {
        $figure = ['revenue' => [], 'purchases' => [], 'payroll' => []];
        $figure[$what] = ['2026-03' => self::m($actual)];
        $facts = new PlausibilityFacts(
            revenue: $figure['revenue'],
            purchases: $figure['purchases'],
            payroll: $figure['payroll'],
            coveredMonths: ['2026-03'],
            targets: ['2026-03' => ['revenue' => self::m('8000'), 'purchases' => self::m('8000'), 'payroll' => self::m('8000'), 'cash' => []]],
        );

        $signals = DossierPlausibility::report($facts)->ofCode($code);

        self::assertCount($flagged ? 1 : 0, $signals);
        if ($flagged) {
            self::assertSame('2026-03', $signals[0]->month);
            self::assertSame(PlausibilityLevel::Look, $signals[0]->level);
            self::assertStringContainsString('mars 2026', $signals[0]->message);
            self::assertStringContainsString(FrenchFormat::amountInEuros(self::m('8000')), $signals[0]->message);
        }
    }

    public function testAMonthTheOperationsDoNotCoverIsNotCompared(): void
    {
        $facts = new PlausibilityFacts(coveredMonths: ['2026-01'], targets: ['2026-02' => ['revenue' => self::m('8000'), 'purchases' => self::m('3000'), 'payroll' => null, 'cash' => []]]);

        self::assertSame([], DossierPlausibility::report($facts)->signals);
    }

    public function testNoRevenueAgainstATargetIsAGap(): void
    {
        $facts = new PlausibilityFacts(coveredMonths: ['2026-01'], targets: ['2026-01' => ['revenue' => self::m('8000'), 'purchases' => self::m('0'), 'payroll' => null, 'cash' => []]]);

        self::assertSame(['scenario.revenue_gap'], DossierPlausibility::report($facts)->codes());
    }

    public function testTheCashIsComparedToItsTargetOnceTheLedgerGivesIt(): void
    {
        $targets = ['2026-01' => ['revenue' => self::m('0'), 'purchases' => self::m('0'), 'payroll' => null, 'cash' => ['512110' => self::m('10000')]]];
        $provisional = new PlausibilityFacts(coveredMonths: ['2026-01'], targets: $targets, cash: ['2026-01' => ['512110' => self::m('8500')]]);

        $report = DossierPlausibility::report($provisional);

        self::assertSame(['scenario.cash_provisional'], $report->codes());
        self::assertSame(PlausibilityLevel::Info, $report->signals[0]->level);

        $final = $provisional->withLedger(['2026-01' => ['512110' => self::m('8500')]], null);
        self::assertSame(['scenario.cash_gap'], DossierPlausibility::report($final)->codes());
        self::assertSame([], DossierPlausibility::report($provisional->withLedger(['2026-01' => ['512110' => self::m('9100')]], null))->signals);
    }

    public function testTheProvisionalResultIsComparedToTheTargetAtFifteenPercent(): void
    {
        $target = self::m('12000');

        self::assertSame(['scenario.result_gap'], DossierPlausibility::report(new PlausibilityFacts(resultTarget: $target, provisionalResult: self::m('9900')))->codes());
        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(resultTarget: $target, provisionalResult: self::m('10500')))->codes());
        self::assertSame(['scenario.result_gap'], DossierPlausibility::report(new PlausibilityFacts(resultTarget: $target, provisionalResult: self::m('-500')))->codes());
        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(resultTarget: $target))->codes());
    }

    public function testTheResultTargetIsBroughtBackToTheMonthsBuilt(): void
    {
        $facts = new PlausibilityFacts(resultTarget: self::m('40000'));

        // Three months of a twelve-month exercise: 10 000,00 aimed, 9 000,00 is within 15 %.
        self::assertSame([], DossierPlausibility::report($facts->withLedger([], self::m('9000'), null, 3, 12))->codes());
        $report = DossierPlausibility::report($facts->withLedger([], self::m('4000'), null, 3, 12));
        self::assertSame(['scenario.result_gap'], $report->codes());
        self::assertStringContainsString(FrenchFormat::amountInEuros(self::m('40000')).' sur l’exercice de 12 mois, soit '.FrenchFormat::amountInEuros(self::m('10000')).' pour 3 mois construits', $report->signals[0]->message);

        // An exercise of eighteen months: 40 000,00 x 3 / 18 = 6 666,67.
        self::assertSame(self::m('6666.67')->cents, $facts->withLedger([], self::m('4000'), null, 3, 18)->resultTargetToDate()?->cents);
        self::assertSame([], DossierPlausibility::report($facts->withLedger([], self::m('6500'), null, 3, 18))->codes());

        // The whole exercise built: the target itself, and the plain sentence.
        $whole = DossierPlausibility::report($facts->withLedger([], self::m('20000'), null, 12, 12));
        self::assertStringContainsString('pour une cible de '.FrenchFormat::amountInEuros(self::m('40000')), $whole->signals[0]->message);
    }

    public function testTheResultAndTheMarkUpAreCorrectedByTheVariationOfStock(): void
    {
        $facts = new PlausibilityFacts(
            revenue: ['2026-01' => self::m('10000')],
            purchases: ['2026-01' => self::m('8000')],
            coveredMonths: ['2026-01'],
            resultTarget: self::m('3000'),
            expectedRatios: [['ratio' => 'gross_margin_rate', 'min' => BigDecimal::of('30'), 'max' => BigDecimal::of('45')]],
            openingStock: self::m('1000'),
        );
        // Opening 1 000, closing 3 000: the cost of the goods sold is 8 000 + 1 000 - 3 000 = 6 000, a mark-up of 40 %,
        // and the raw result of 1 000 becomes 3 000 once the variation of 2 000 is counted.
        $counted = $facts->withLedger([], self::m('1000'), new PlausibilityStock(self::m('1000'), self::m('1000'), self::m('3000'), '2026-01', false, true), 1, 1);

        self::assertSame(self::m('6000')->cents, $counted->costOfGoodsSold(self::m('8000'))?->cents);
        self::assertSame(self::m('3000')->cents, $counted->resultToDate()?->cents);
        self::assertSame([], DossierPlausibility::report($counted)->codes());

        // A ledger that books the variation (603) already holds it in the result.
        $booked = $facts->withLedger([], self::m('3000'), new PlausibilityStock(self::m('1000'), self::m('1000'), self::m('3000'), '2026-01', true, true), 1, 1);
        self::assertSame(self::m('3000')->cents, $booked->resultToDate()?->cents);
    }

    public function testAStockWithoutClosingInventoryIsSaidRatherThanMeasured(): void
    {
        $facts = new PlausibilityFacts(
            revenue: ['2026-01' => self::m('10000')],
            purchases: ['2026-01' => self::m('8000')],
            coveredMonths: ['2026-01'],
            resultTarget: self::m('3000'),
            expectedRatios: [['ratio' => 'gross_margin_rate', 'min' => BigDecimal::of('30'), 'max' => BigDecimal::of('45')]],
            openingStock: self::m('1000'),
        );

        // Before the ledger: the variation is unknown, the mark-up is not measured on purchases alone, and it is said.
        $preview = DossierPlausibility::report($facts);
        self::assertSame(['stock.variation_unknown'], $preview->codes());
        self::assertStringContainsString('Le taux de marque n', $preview->signals[0]->message);
        self::assertStringContainsString('une fois le mois assemblé', $preview->signals[0]->message);

        $report = DossierPlausibility::report($facts->withLedger([], self::m('1000'), new PlausibilityStock(self::m('1000'), self::m('1000'), null, '2026-01', false, true), 1, 1));
        self::assertSame(['stock.variation_unknown'], $report->codes());
        self::assertSame(PlausibilityLevel::Info, $report->signals[0]->level);
        self::assertStringContainsString('Le taux de marque et le résultat provisoire ne sont pas comparés au scénario', $report->signals[0]->message);
        self::assertStringContainsString('`stock_count`', $report->signals[0]->message);
        self::assertStringContainsString('janvier 2026', $report->signals[0]->message);
    }

    public function testACashBelowTheAuthorisedOverdraftIsPointedAt(): void
    {
        $facts = new PlausibilityFacts(overdrafts: ['512110' => self::m('5000')], cash: ['2026-02' => ['512110' => self::m('-5200'), '512200' => self::m('-9000')], '2026-03' => ['512110' => self::m('-4900')]]);

        $signals = DossierPlausibility::report($facts)->ofCode('cash.overdraft');

        self::assertCount(1, $signals, 'a bank with no overdraft named is not judged, a balance above the limit is fine');
        self::assertSame('2026-02', $signals[0]->month);
        self::assertStringContainsString('512110', $signals[0]->message);
        self::assertStringContainsString(FrenchFormat::amountInEuros(self::m('5000')), $signals[0]->message);
    }

    public function testTheRatiosAreMeasuredAgainstTheRangesTheScenarioFixed(): void
    {
        $range = static fn (string $ratio, string $min, string $max): array => ['ratio' => $ratio, 'min' => BigDecimal::of($min), 'max' => BigDecimal::of($max)];
        $facts = new PlausibilityFacts(
            revenue: ['2026-01' => self::m('6000'), '2026-02' => self::m('4000')],
            purchases: ['2026-01' => self::m('3000'), '2026-02' => self::m('2000')],
            payroll: ['2026-01' => self::m('1000'), '2026-02' => self::m('1000'), '2025-12' => self::m('99999')],
            coveredMonths: ['2026-01', '2026-02'],
            expectedRatios: [
                $range('purchases_share', '30', '45'),   // 5 000 / 10 000 = 50 : out
                $range('payroll_share', '15', '25'),     // 2 000 / 10 000 = 20 : in (December 2025 is outside the months covered)
                $range('gross_margin_rate', '55', '65'), // (10 000 - 5 000) / 10 000 = 50 : out
                $range('customer_days', '0', '30'),      // (30 + 40) / 2 = 35 : out
                $range('supplier_days', '0', '60'),      // (45 + 50) / 2 = 47,5 : in
                $range('stock_days', '20', '40'),        // 1 800 × 59 days / 5 000 = 21,24 : in
            ],
            customerDelays: [['days' => 30, 'terms' => 30], ['days' => 40, 'terms' => 30]],
            supplierDelays: [['days' => 45, 'terms' => 45], ['days' => 50, 'terms' => 45]],
            openingStock: self::m('1800'),
            coveredDays: 59,
            // An inventory of February finds the stock the opening gave: no variation (step 10.Q).
            stock: new PlausibilityStock(self::m('1800'), self::m('1800'), self::m('1800'), '2026-02', false, true),
        );

        $signals = DossierPlausibility::report($facts)->ofCode('ratio.out_of_range');

        self::assertSame(['expected_ratios.purchases_share', 'expected_ratios.gross_margin_rate', 'expected_ratios.customer_days'], array_map(static fn ($signal): ?string => $signal->path, $signals));
        self::assertStringContainsString('50 %', $signals[0]->message);
        self::assertStringContainsString('30 à 45 %', $signals[0]->message);
        self::assertStringContainsString('35 jours', $signals[2]->message);
    }

    public function testTheStockRotationReadsTheOpeningStockOverThePurchasesOfThePeriod(): void
    {
        $facts = new PlausibilityFacts(
            purchases: ['2026-01' => self::m('5000')],
            coveredMonths: ['2026-01'],
            expectedRatios: [['ratio' => 'stock_days', 'min' => BigDecimal::of('20'), 'max' => BigDecimal::of('40')]],
            openingStock: self::m('1800'),
            coveredDays: 31,
        );

        // 1 800 × 31 / 5 000 = 11,16, one decimal: 11,2 days.
        $signals = DossierPlausibility::report($facts)->ofCode('ratio.out_of_range');

        self::assertCount(1, $signals);
        self::assertStringContainsString('11,2 jours', $signals[0]->message);
    }

    public function testARatioWithNothingToMeasureIsLeftAlone(): void
    {
        $facts = new PlausibilityFacts(
            coveredMonths: ['2026-01'],
            expectedRatios: [['ratio' => 'payroll_share', 'min' => BigDecimal::of('1'), 'max' => BigDecimal::of('2')], ['ratio' => 'customer_days', 'min' => BigDecimal::of('1'), 'max' => BigDecimal::of('2')]],
        );

        self::assertSame([], DossierPlausibility::report($facts)->signals);
    }

    public function testAnAverageDelayBeyondOneAndAHalfTheTermsIsPointedAt(): void
    {
        // Terms 30 + 30 = 60, one and a half times 90: 40 + 50 = 90 is the limit, tolerated.
        $limit = new PlausibilityFacts(customerDelays: [['days' => 40, 'terms' => 30], ['days' => 50, 'terms' => 30]]);
        self::assertSame([], DossierPlausibility::report($limit)->signals);

        $beyond = new PlausibilityFacts(customerDelays: [['days' => 40, 'terms' => 30], ['days' => 51, 'terms' => 30]], supplierDelays: [['days' => 70, 'terms' => 30]]);
        $report = DossierPlausibility::report($beyond);

        self::assertSame(['delay.customers', 'delay.suppliers'], $report->codes());
        self::assertStringContainsString('45,5 jours', $report->signals[0]->message);
        self::assertStringContainsString('30 jours', $report->signals[0]->message);
        self::assertStringContainsString('2 factures', $report->signals[0]->message);
    }

    public function testCashTermsHaveNoDelayToCompareTo(): void
    {
        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(customerDelays: [['days' => 12, 'terms' => 0]]))->signals);
    }

    public function testASundayAndAPublicHolidayAreGroupedByDay(): void
    {
        $on = static fn (string $date, string $path): array => ['chunk' => 'operations 2026-01', 'path' => $path, 'kind' => 'purchase', 'date' => new \DateTimeImmutable($date)];
        $facts = new PlausibilityFacts(operations: [
            $on('2026-01-10', 'operations[0]'), // a Saturday
            $on('2026-01-11', 'operations[1]'), // a Sunday
            $on('2026-01-11', 'operations[2]'),
            $on('2026-05-01', 'operations[3]'), // Labour Day, a Friday
            $on('2026-04-06', 'operations[4]'), // Easter Monday
            $on('2026-01-12', 'operations[5]'), // a Monday
        ]);

        $report = DossierPlausibility::report($facts);

        self::assertSame(['calendar.sunday', 'calendar.holiday', 'calendar.holiday'], $report->codes());
        self::assertSame('2026-01', $report->signals[0]->month);
        self::assertSame('operations 2026-01 : operations[1]', $report->signals[0]->path);
        self::assertStringContainsString('2 opérations datées du dimanche', $report->signals[0]->message);
        self::assertStringContainsString('dimanche 11 janvier 2026', $report->signals[0]->message);
        self::assertStringContainsString('lundi 6 avril 2026', $report->signals[1]->message);
        self::assertStringContainsString('vendredi 1er mai 2026', $report->signals[2]->message);
    }

    public function testAMonthWithNoPrintedPieceIsPointedAtWhenAMissionProcessesPieces(): void
    {
        $facts = new PlausibilityFacts(coveredMonths: ['2026-01', '2026-02'], printed: ['2026-01' => 0, '2026-02' => 2], missionsProcessPieces: true);
        $report = DossierPlausibility::report($facts);

        self::assertSame(['calendar.no_printed_piece'], $report->codes());
        self::assertSame('2026-01', $report->signals[0]->month);

        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(coveredMonths: ['2026-01'], printed: ['2026-01' => 0]))->signals);
    }

    public function testAnArticleFollowedWithoutMovementIsPointedAtOnceTheExerciseIsCovered(): void
    {
        $facts = new PlausibilityFacts(complete: true, trackedArticles: ['FARINE', 'LEVURE', 'SEL', 'BEURRE', 'SUCRE', 'OEUF', 'LAIT'], movedArticles: ['LEVURE']);

        $signals = DossierPlausibility::report($facts)->ofCode('stock.no_movement');

        self::assertCount(1, $signals);
        self::assertStringContainsString('6 articles suivis en stock n’ont aucun mouvement', $signals[0]->message);
        self::assertStringContainsString('FARINE, SEL, BEURRE, SUCRE, OEUF et 1 autres', $signals[0]->message);

        $one = new PlausibilityFacts(complete: true, trackedArticles: ['FARINE'], movedArticles: []);
        self::assertStringContainsString('1 article suivi en stock n’a aucun mouvement', DossierPlausibility::report($one)->signals[0]->message);

        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(complete: false, trackedArticles: ['FARINE']))->signals);
        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(complete: true, trackedArticles: ['FARINE'], movedArticles: ['FARINE']))->signals);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>}> */
    public static function balancings(): iterable
    {
        // The total of the balance is 90 000,00: 5 % is 4 500,00.
        yield 'credit of 5 000 on 110000: too much, right side' => ['110000', '0.00', '5000.00', ['opening.balancing_share']];
        yield 'credit of 4 500 on 110000: the limit' => ['110000', '0.00', '4500.00', []];
        yield 'credit of 100 on 110000: fine' => ['110000', '0.00', '100.00', []];
        yield 'debit of 100 on 110000: wrong side' => ['110000', '100.00', '0.00', ['opening.balancing_sign']];
        yield 'debit of 6 000 on 110000: both' => ['110000', '6000.00', '0.00', ['opening.balancing_share', 'opening.balancing_sign']];
        yield 'credit of 100 on 119000: wrong side' => ['119000', '0.00', '100.00', ['opening.balancing_sign']];
        yield 'debit of 100 on 119000: fine' => ['119000', '100.00', '0.00', []];
        yield 'credit of 100 on a bank: wrong side' => ['512110', '0.00', '100.00', ['opening.balancing_sign']];
        yield 'debit of 100 on a bank: fine' => ['512110', '100.00', '0.00', []];
    }

    /** @param list<string> $codes */
    #[DataProvider('balancings')]
    public function testTheBalancingAccountOfTheOpening(string $account, string $debit, string $credit, array $codes): void
    {
        $facts = new PlausibilityFacts(balancing: ['account' => $account, 'debit' => self::m($debit), 'credit' => self::m($credit)], openingTotal: self::m('90000'));

        self::assertSame($codes, DossierPlausibility::report($facts)->codes());
    }

    /** A carry-forward past 5 % may be wanted (a past result left unallocated, recette 10.17): the signal asks, it does not judge. */
    public function testAShareOfTheBalancingAsksWhetherTheCarryForwardIsWanted(): void
    {
        $facts = new PlausibilityFacts(balancing: ['account' => '110000', 'debit' => self::m('0'), 'credit' => self::m('6506.93')], openingTotal: self::m('90000'));

        $signal = DossierPlausibility::report($facts)->ofCode('opening.balancing_share')[0];

        self::assertSame(PlausibilityLevel::Look, $signal->level);
        self::assertStringContainsString('vérifie que ce report à nouveau est voulu', $signal->message);
        self::assertStringNotContainsString('n’équilibrent pas', $signal->message);
    }

    public function testAnOpeningThatBalancesOnItsOwnSaysNothing(): void
    {
        $facts = new PlausibilityFacts(balancing: ['account' => '110000', 'debit' => Money::zero(), 'credit' => Money::zero()], openingTotal: self::m('90000'));

        self::assertSame([], DossierPlausibility::report($facts)->signals);
    }

    public function testAProcessOfTheLibraryNoMissionWorksIsPointedAt(): void
    {
        $facts = new PlausibilityFacts(processes: ['P1', 'P2', 'P4'], missionProcesses: ['P1']);

        $signals = DossierPlausibility::report($facts)->ofCode('missions.process_unworked');

        self::assertCount(2, $signals);
        self::assertStringContainsString('P2', $signals[0]->message);
        self::assertStringContainsString('P4', $signals[1]->message);

        self::assertSame([], DossierPlausibility::report(new PlausibilityFacts(processes: ['P1', 'P2']))->signals, 'no chunk missions yet: nothing to measure');
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function statements(): iterable
    {
        yield 'a figure with a decimal comma' => ['Le total de la facture est de 1 234,50 € TTC.', '234,50'];
        yield 'a small amount' => ['Les frais sont de 12,5 euros.', '12,5'];
        yield 'a marker' => ['La facture de {{achat:F0001:MV-26-0031:ttc}} € est arrivée deux fois.', null];
        yield 'a marker with a figure beside it' => ['Soit {{vente:V1:ttc}} € sur 3 factures.', null];
        yield 'a rate' => ['Le taux de TVA est de 5,5 %.', null];
        yield 'a date and a whole number' => ['Nous sommes le 06/03/2026 : 12 pièces attendent.', null];
    }

    #[DataProvider('statements')]
    public function testAnAmountWrittenByHandInAStatementIsPointedAt(string $text, ?string $found): void
    {
        $facts = new PlausibilityFacts(statements: [['path' => 'missions[0].statement', 'text' => $text]]);

        $signals = DossierPlausibility::report($facts)->ofCode('missions.hand_written_amount');

        self::assertCount(null === $found ? 0 : 1, $signals);
        if (null !== $found) {
            self::assertStringContainsString('« '.$found.' »', $signals[0]->message);
            self::assertSame('missions[0].statement', $signals[0]->path);
            self::assertStringContainsString('marqueur', $signals[0]->message);
        }
    }

    public function testTheNamesToRereadAreCarriedAndTheReportSerialises(): void
    {
        $names = [['kind' => 'person', 'value' => 'Marc Fournil', 'path' => 'employees[0].last_name']];
        $report = DossierPlausibility::report(new PlausibilityFacts(complete: true, trackedArticles: ['FARINE'], names: $names));

        self::assertSame($names, $report->names);
        $array = $report->toArray();
        self::assertSame($names, $array['names']);
        self::assertSame(['code' => 'stock.no_movement', 'level' => 'look', 'message' => $report->signals[0]->message, 'month' => null, 'path' => 'articles'], $array['signals'][0]);
    }

    private static function m(string $euros): Money
    {
        return Money::euros($euros);
    }
}
