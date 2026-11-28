<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Costs;

use App\Enum\Analytics\CostCentreRole;
use App\Service\Analytics\Costs\BreakEvenChart;
use App\Service\Analytics\Costs\CentreSplit;
use App\Service\Analytics\Costs\CostCentre;
use App\Service\Analytics\Costs\CostLine;
use App\Service\Analytics\Costs\CostMaterial;
use App\Service\Analytics\Costs\CostProduct;
use App\Service\Analytics\Costs\CostStudyRefused;
use App\Service\Analytics\Costs\FullCostInput;
use App\Service\Analytics\Costs\FullCosts;
use App\Service\Analytics\Costs\PartialCostInput;
use App\Service\Analytics\Costs\PartialCostInputs;
use App\Service\Analytics\Costs\PartialCostResult;
use App\Service\Analytics\Costs\PartialCosts;
use App\Service\Analytics\Costs\PartialProduct;
use App\Service\Analytics\Costs\PrimaryCharge;
use App\Service\Analytics\Costs\VariableElement;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The partial-cost method on cases written by hand (lot 5, step 5.2b): every expected figure below
 * was worked out on paper, not copied from the code's output.
 */
final class PartialCostsTest extends TestCase
{
    /**
     * The textbook single product, over the year 2026 (365 days): 10 000 units sold at 50,00, a
     * variable cost of 30,00 a unit, 120 000,00 of fixed charges.
     *   CA 500 000; CV 300 000; MCV 200 000, 20,00 a unit, rate 40 %; result 80 000.
     *   Threshold 120 000 ÷ 0,40 = 300 000,00, 120 000 ÷ 20 = 6 000 units.
     *   Point mort 365 × 120 000 ÷ 200 000 = 219 days → the 219th day of 2026 = 7 August.
     *   Marge de sécurité 200 000,00, indice 40 %; levier 200 000 ÷ 80 000 = 2,50.
     */
    public function testSingleProductTextbookCase(): void
    {
        $result = PartialCosts::compute(new PartialCostInput(
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            [self::product('P', '10000', '50', ['30'])],
            [self::fixed('120000')],
        ));

        $costs = $result->products[0];
        self::assertSame(['partial.P.var.e0' => 30_000_000, 'partial.P.variable' => 30_000_000, 'partial.P.margin' => 20_000_000, 'partial.P.specific_margin' => 20_000_000], self::lines($costs->lines));
        self::assertSame(2_000, $costs->lines[3]->unit?->cents);
        self::assertSame('40.00', (string) $costs->rate);
        self::assertSame(365, $result->periodDays);
        self::assertSame(8_000_000, $result->result->cents);
        self::assertSame(30_000_000, $result->threshold?->cents);
        self::assertSame(['6000.00', 6000], [(string) $costs->thresholdQuantity, $costs->unitsToSell]);
        self::assertSame('219.00', (string) $result->thresholdDays);
        self::assertSame('2026-08-07', $result->pointMort?->format('Y-m-d'));
        self::assertSame(20_000_000, $result->safety?->cents);
        self::assertSame('40.00', (string) $result->safetyIndex);
        self::assertSame('2.50', (string) $result->leverage);
    }

    /**
     * The textbook specific costs, two products over 2026: A 2 000 sold at 100, variable 60, specific
     * fixed 30 000; B 1 000 sold at 150, variable 120, specific fixed 20 000; 75 000 of fixed charges
     * in all, 25 000 of them common.
     *   A: CA 200 000, MCV 80 000 (40 %), marge sur coût spécifique 50 000;
     *   B: CA 150 000, MCV 30 000 (20 %), marge sur coût spécifique 10 000;
     *   CA 350 000, MCV 110 000, rate 31,428… = 31,43 %; result 60 000 − 25 000 = 35 000.
     *   Threshold 75 000 × 350 000 ÷ 110 000 = 238 636,3636… = 238 636,36; at the mix,
     *   A 2 000 × 75 ÷ 110 = 1 363,636… (1 364 units), B 681,818… (682).
     *   Point mort 365 × 75 ÷ 110 = 248,86 days → the 249th day = 6 September.
     *   Marge de sécurité 111 363,64, indice 31,818… = 31,82 %; levier 110 000 ÷ 35 000 = 3,142… = 3,14.
     */
    public function testSpecificCostsTextbookCase(): void
    {
        $result = PartialCosts::compute(new PartialCostInput(
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            [self::product('A', '2000', '100', ['60'], '30000'), self::product('B', '1000', '150', ['120'], '20000')],
            [self::fixed('75000')],
        ));

        [$a, $b] = $result->products;
        self::assertSame([8_000_000, '40.00', 5_000_000], [$a->margin->cents, (string) $a->rate, $a->specificMargin->cents]);
        self::assertSame([3_000_000, '20.00', 1_000_000], [$b->margin->cents, (string) $b->rate, $b->specificMargin->cents]);
        self::assertSame([35_000_000, 11_000_000, '31.43'], [$result->sales->cents, $result->margin->cents, (string) $result->rate]);
        self::assertSame([7_500_000, 5_000_000, 2_500_000, 3_500_000], [$result->fixedTotal->cents, $result->specific->cents, $result->common->cents, $result->result->cents]);
        self::assertSame(23_863_636, $result->threshold?->cents);
        self::assertSame([['1363.64', 1364], ['681.82', 682]], [[(string) $a->thresholdQuantity, $a->unitsToSell], [(string) $b->thresholdQuantity, $b->unitsToSell]]);
        self::assertSame(['248.86', '2026-09-06'], [(string) $result->thresholdDays, $result->pointMort?->format('Y-m-d')]);
        self::assertSame([11_136_364, '31.82', '3.14'], [$result->safety?->cents, (string) $result->safetyIndex, (string) $result->leverage]);

        // What a student fills at « Aucun filet »: the ratios in hundredths, typed as amounts are.
        $cells = array_map(static fn (Money $amount): int => $amount->cents, $result->cells());
        self::assertSame(3143, $cells['partial.rate']);
        self::assertSame(136_364, $cells['partial.A.threshold_quantity']);
        self::assertSame(24_886, $cells['partial.threshold_days']);
        self::assertSame(314, $cells['partial.leverage']);
        self::assertSame(2_500_000, $cells['partial.common']);
        self::assertArrayNotHasKey('', $cells);
    }

    /**
     * The textbook rational imputation. Centre M: 50 000 of charges, 40 % variable (20 000) and
     * 30 000 fixed, 900 hours worked for a normal 1 000: coefficient 0,9, fixed imputed 27 000, cost of
     * under-activity 3 000, 47 000 imputed, 52,222… = 52,22 an hour. Centre E: 12 000, all fixed,
     * 1 100 hours for 1 000: coefficient 1,1, 13 200 imputed, a bonus of 1 200, 12,00 an hour.
     * Centre D, no normal activity: not imputed rationally.
     */
    public function testRationalImputationTextbookCase(): void
    {
        $result = PartialCosts::compute(new PartialCostInput(
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-01-31'),
            [],
            [],
            [
                CentreSplit::of(self::centre('M', '900'), Money::euros('50000'), BigDecimal::of(40), BigDecimal::of(1000)),
                CentreSplit::of(self::centre('E', '1100'), Money::euros('12000'), BigDecimal::zero(), BigDecimal::of(1000)),
                CentreSplit::of(self::centre('D', '10'), Money::euros('500'), BigDecimal::of(50)),
            ],
        ));

        self::assertSame([
            ['M', 2_000_000, 3_000_000, '0.9000', 2_700_000, -300_000, 4_700_000, 5_222, true],
            ['E', 0, 1_200_000, '1.1000', 1_320_000, 120_000, 1_320_000, 1_200, false],
        ], array_map(static fn ($row): array => [
            $row->split->centre->code, $row->split->variable->cents, $row->split->fixed->cents, (string) $row->coefficient,
            $row->imputedFixed->cents, $row->difference->cents, $row->imputed->cents, $row->unitCost?->cents, $row->isUnderActivity(),
        ], $result->rational));
        self::assertNull($result->threshold, 'No sales: no threshold.');
    }

    /**
     * The demonstration's study (FullCostsTest::testTheDemonstrationStudy, PF009 only) with the
     * partial hypotheses of fixtures/demo/analytics.yaml: ATELIER 40 % variable, normal 2 500 h;
     * POSE 60 % variable, normal 600 h; PF009 300,00 of specific fixed charges. First quarter: 90 days.
     *   ATELIER 12 948,61: variable 5 179,444 = 5 179,44, fixed 7 769,17; per hour (2 400)
     *   2,158… = 2,16 and 3,237… = 3,24. POSE 1 649,72: variable 989,832 = 989,83, fixed 659,89;
     *   per hour (520) 1,903… = 1,90 and 1,269… = 1,27.
     *   PF009, 3 sold at 7 950,00 = 23 850,00: materials 3 656,48 (as the full cost), labour 132 h ×
     *   32 = 4 224,00, workshop 132 × 2,16 = 285,12, laying 36 × 1,90 = 68,40 → variable 8 234,00
     *   (2 744,67 a unit); MCV 15 616,00 (5 205,33), rate 65,476… = 65,48 %; marge sur coût
     *   spécifique 15 316,00.
     *   Fixed 7 769,17 + 659,89 = 8 429,06, common 8 129,06; result 7 186,94.
     *   Threshold 8 429,06 × 23 850 ÷ 15 616 = 12 873,529… = 12 873,53; 3 × 8 429,06 ÷ 15 616 = 1,62
     *   (2 units); point mort 90 × 8 429,06 ÷ 15 616 = 48,58 days → day 49 = 18 February 2026;
     *   marge de sécurité 10 976,47, indice 46,02 %; levier 15 616 ÷ 7 186,94 = 2,172… = 2,17.
     *   Rational: ATELIER 2 400 ÷ 2 500 = 0,96, fixed imputed 7 458,4032 = 7 458,40, under-activity
     *   −310,77, 12 637,84 imputed, 5,265… = 5,27 an hour; POSE 520 ÷ 600 = 0,8667, 571,9047 = 571,90,
     *   −87,99, 1 561,73, 3,003… = 3,00.
     */
    public function testTheDemonstrationStudy(): void
    {
        $input = new FullCostInput(
            [
                new CostCentre('ADMINISTRATION', 'Administration', CostCentreRole::Auxiliary, ['ATELIER' => BigDecimal::of(60), 'POSE' => BigDecimal::of(25), 'BUREAU_ETUDES' => BigDecimal::of(15)]),
                new CostCentre('ATELIER', 'Atelier de fabrication', CostCentreRole::Production, unit: 'heure de main-d’œuvre directe', quantity: BigDecimal::of(2400)),
                new CostCentre('BUREAU_ETUDES', 'Bureau d’études', CostCentreRole::Auxiliary, ['ATELIER' => BigDecimal::of(70), 'POSE' => BigDecimal::of(20), 'ADMINISTRATION' => BigDecimal::of(10)]),
                new CostCentre('POSE', 'Pose sur chantier', CostCentreRole::Distribution, unit: 'heure de pose', quantity: BigDecimal::of(520)),
            ],
            [
                new PrimaryCharge('606100', 'Fournitures', ['ADMINISTRATION' => Money::euros('430.50'), 'ATELIER' => Money::euros('2439.50')]),
                new PrimaryCharge('606110', 'Carburants', ['ADMINISTRATION' => Money::euros('61.81'), 'POSE' => Money::euros('556.52')]),
                new PrimaryCharge('613200', 'Locations immobilières', ['ADMINISTRATION' => Money::euros('1440'), 'BUREAU_ETUDES' => Money::euros('480'), 'ATELIER' => Money::euros('7530'), 'POSE' => Money::euros('150')]),
                new PrimaryCharge('624100', 'Transports sur achats', ['ATELIER' => Money::euros('510')]),
                new PrimaryCharge(null, 'Charges supplétives', ['ADMINISTRATION' => Money::euros('1000')]),
            ],
            Money::euros('32'),
            [new CostProduct('PF009', 'Escalier', BigDecimal::of(3), BigDecimal::of(3), Money::euros('7950'), BigDecimal::zero(), Money::zero(), BigDecimal::of(44), [
                new CostMaterial('MP003', 'Chêne avivé 54 mm', BigDecimal::of('0.62'), Money::euros('1228.75'), 'CMUP'),
                new CostMaterial('MP002', 'Chêne avivé 41 mm', BigDecimal::of('0.18'), Money::euros('1180'), 'CMUP'),
                new CostMaterial('MP012', 'Panneau 3 plis', BigDecimal::of(1), Money::euros('132'), 'CMUP'),
                new CostMaterial('MC001', 'Colle', BigDecimal::of('1.5'), Money::euros('9.40'), 'CMUP'),
                new CostMaterial('MC002', 'Vis', BigDecimal::of(1), Money::euros('14.80'), 'CMUP'),
                new CostMaterial('MC005', 'Vernis', BigDecimal::of(3), Money::euros('21.90'), 'CMUP'),
                new CostMaterial('MC003', 'Abrasif', BigDecimal::of('0.5'), Money::euros('36'), 'CMUP'),
            ], ['ATELIER' => BigDecimal::of(44), 'POSE' => BigDecimal::of(12)])],
        );
        $result = PartialCosts::compute(PartialCostInputs::build($input, FullCosts::compute($input), [
            'centres' => ['ATELIER' => ['variable' => '40', 'normal' => '2500'], 'POSE' => ['variable' => '60', 'normal' => '600']],
            'products' => ['PF009' => ['specific' => 30_000]],
        ], new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31')));

        $costs = $result->products[0];
        $lines = self::lines($costs->lines);
        self::assertSame([422_400, 28_512, 6_840, 823_400, 1_561_600, 1_531_600], [$lines['partial.PF009.var.labour'], $lines['partial.PF009.var.centre.ATELIER'], $lines['partial.PF009.var.centre.POSE'], $lines['partial.PF009.variable'], $lines['partial.PF009.margin'], $lines['partial.PF009.specific_margin']]);
        self::assertSame(228_548, $lines['partial.PF009.var.material.MP003']);
        self::assertSame([274_467, 520_533, '65.48'], [$costs->lines[11]->unit?->cents, $costs->lines[12]->unit?->cents, (string) $costs->rate]);
        self::assertSame(['partial.fixed.ATELIER' => 776_917, 'partial.fixed.POSE' => 65_989], self::lines($result->fixed));
        self::assertSame([842_906, 812_906, 718_694], [$result->fixedTotal->cents, $result->common->cents, $result->result->cents]);
        self::assertSame(1_287_353, $result->threshold?->cents);
        self::assertSame(['1.62', 2], [(string) $costs->thresholdQuantity, $costs->unitsToSell]);
        self::assertSame(['48.58', '2026-02-18', 90], [(string) $result->thresholdDays, $result->pointMort?->format('Y-m-d'), $result->periodDays]);
        self::assertSame([1_097_647, '46.02', '2.17'], [$result->safety?->cents, (string) $result->safetyIndex, (string) $result->leverage]);
        self::assertSame([
            ['ATELIER', 517_944, 776_917, '0.9600', 745_840, -31_077, 1_263_784, 527],
            ['POSE', 98_983, 65_989, '0.8667', 57_190, -8_799, 156_173, 300],
        ], array_map(static fn ($row): array => [
            $row->split->centre->code, $row->split->variable->cents, $row->split->fixed->cents, (string) $row->coefficient,
            $row->imputedFixed->cents, $row->difference->cents, $row->imputed->cents, $row->unitCost?->cents,
        ], $result->rational));
        self::assertSame([216, 324, 190, 127], [$result->rational[0]->split->variableUnit?->cents, $result->rational[0]->split->fixedUnit?->cents, $result->rational[1]->split->variableUnit?->cents, $result->rational[1]->split->fixedUnit?->cents]);
    }

    /**
     * A margin that covers nothing gives no threshold; a threshold beyond the sales is reached after
     * the period (no point mort in it); specific charges larger than the fixed charges are refused.
     */
    public function testWhatHasNoThresholdOrIsRefused(): void
    {
        $period = [new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')];
        $loss = PartialCosts::compute(new PartialCostInput(...[...$period, [self::product('P', '10', '50', ['60'])], [self::fixed('100')]]));
        self::assertSame(-10_000, $loss->margin->cents);
        self::assertNull($loss->threshold);
        self::assertNull($loss->pointMort);
        self::assertNull($loss->leverage);
        self::assertNull($loss->products[0]->unitsToSell);

        // MCV 200, fixed 300: threshold 1 500,00 for 1 000 of sales, 31 × 1,5 = 46,5 days.
        $late = PartialCosts::compute(new PartialCostInput(...[...$period, [self::product('P', '10', '100', ['80'])], [self::fixed('300')]]));
        self::assertSame(150_000, $late->threshold?->cents);
        self::assertSame('46.50', (string) $late->thresholdDays);
        self::assertNull($late->pointMort);
        self::assertSame(-50_000, $late->safety?->cents);
        self::assertNull($late->leverage, 'A loss: no levier opérationnel.');

        $this->expectException(CostStudyRefused::class);
        PartialCosts::compute(new PartialCostInput(...[...$period, [self::product('P', '10', '100', ['80'], '400')], [self::fixed('300')]]));
    }

    /**
     * The chart of the threshold: the marge sur coût variable from the origin and the fixed charges,
     * crossing at the threshold. Single product above: CA 500 000, MCV 200 000, fixed 120 000,
     * threshold 300 000. The axis of sales runs to 600 000 (500 000 × 1,2, the next 100 000), the
     * amounts to 250 000 (the margin there, 240 000, then the next 50 000).
     */
    public function testTheChartOfTheThreshold(): void
    {
        $chart = BreakEvenChart::of(self::single());

        self::assertNotNull($chart);
        self::assertSame([600_000, 250_000], [$chart->xMax, $chart->yMax]);
        self::assertSame(['0', '100 000', '200 000', '300 000', '400 000', '500 000', '600 000'], array_map(static fn (array $tick): string => str_replace("\u{202F}", ' ', $tick['label']), $chart->xTicks));
        // Threshold at 300 000 of 600 000 across 536 px from 64: x = 332; 120 000 of 250 000 over
        // 228 px from 16: y = 244 − 109,44 = 134,56 → 134,6.
        self::assertSame(['332.0', '134.6'], [$chart->threshold['x'], $chart->threshold['y']]);
        self::assertSame(['600.0', '25.1'], [$chart->margin['x2'], $chart->margin['y2']]);
        self::assertNull(BreakEvenChart::of(PartialCosts::compute(new PartialCostInput(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'), [self::product('P', '1', '10', ['20'])], [self::fixed('1')]))));
    }

    private static function single(): PartialCostResult
    {
        return PartialCosts::compute(new PartialCostInput(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), [self::product('P', '10000', '50', ['30'])], [self::fixed('120000')]));
    }

    /** @param list<string> $variableCosts per unit */
    private static function product(string $code, string $sold, string $price, array $variableCosts, string $specific = '0'): PartialProduct
    {
        $elements = [];
        foreach ($variableCosts as $index => $cost) {
            $elements[] = new VariableElement('e'.$index, 'Coût variable', BigDecimal::one(), Money::euros($cost), 'énoncé');
        }

        return new PartialProduct($code, 'Produit '.$code, BigDecimal::of($sold), Money::euros($price), $elements, Money::euros($specific));
    }

    private static function fixed(string $euros): CostLine
    {
        return new CostLine('partial.fixed.F', 'Charges fixes', null, null, Money::euros($euros), 'énoncé');
    }

    private static function centre(string $code, string $hours): CostCentre
    {
        return new CostCentre($code, 'Centre '.$code, CostCentreRole::Production, unit: 'heure', quantity: BigDecimal::of($hours));
    }

    /**
     * @param list<CostLine> $lines
     *
     * @return array<string, int>
     */
    private static function lines(array $lines): array
    {
        $cents = [];
        foreach ($lines as $line) {
            if ('' !== $line->id) {
                $cents[$line->id] = $line->amount->cents;
            }
        }

        return $cents;
    }
}
