<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Costs;

use App\Enum\Analytics\CostCentreRole;
use App\Service\Analytics\Costs\CostCentre;
use App\Service\Analytics\Costs\CostLine;
use App\Service\Analytics\Costs\CostMaterial;
use App\Service\Analytics\Costs\CostProduct;
use App\Service\Analytics\Costs\CostStudyRefused;
use App\Service\Analytics\Costs\FullCostInput;
use App\Service\Analytics\Costs\FullCosts;
use App\Service\Analytics\Costs\PrimaryCharge;
use App\Service\Analytics\Costs\ReciprocalServices;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The full-cost method on cases written by hand (lot 5, step 5.2): every expected figure below
 * was worked out on paper, not copied from the code's output.
 */
final class FullCostsTest extends TestCase
{
    /**
     * A textbook case of reciprocal services. Administration (9 300) and Entretien (5 000) serve
     * each other: ADM = 9 300 + 10 % ENT, ENT = 5 000 + 20 % ADM, so 0,98 ADM = 9 300 + 500 →
     * ADM = 10 000, ENT = 7 000.
     *   ADM 10 000 → ENT 20 % 2 000, APPRO 20 % 2 000, ATELIER 40 % 4 000, DISTRIB 20 % 2 000;
     *   ENT  7 000 → ADM 10 % 700, APPRO 10 % 700, ATELIER 60 % 4 200, DISTRIB 20 % 1 400.
     * Secondary totals: APPRO 6 000 + 2 000 + 700 = 8 700; ATELIER 24 000 + 4 000 + 4 200 = 32 200;
     * DISTRIB 10 000 + 2 000 + 1 400 = 13 400 (54 300 in all, as the primary distribution).
     * Units of work: 8 700 / 2 900 kg = 3,00; 32 200 / 1 400 h-machine = 23,00; 13 400 / 1 340
     * (100 € de CA) = 10,00.
     *
     * Product P: 100 produced, 80 sold at 700,00; 20 in stock at 495,00 (9 900,00).
     *   materials 20 kg × 100 = 2 000 kg × 4,50 = 9 000,00; supply 20 kg × 100 = 2 000 × 3,00 = 6 000,00
     *   → purchase cost 15 000,00;
     *   labour 5 h × 100 = 500 h × 25,00 = 12 500,00; workshop 10 h × 100 = 1 000 × 23,00 = 23 000,00
     *   → production cost 50 500,00, 505,00 a unit;
     *   available 120 for 60 400,00 → CMUP 503,333… = 503,33; sold 80 × 503,33 = 40 266,40;
     *   closing 40 for 20 133,60;
     *   distribution 7 × 80 = 560 × 10,00 = 5 600,00 → cost price 45 866,40, 573,33 a unit;
     *   sales 80 × 700,00 = 56 000,00 → result 10 133,60, 126,67 a unit.
     * Left in the centres: APPRO 8 700 − 6 000 = 2 700; ATELIER 32 200 − 23 000 = 9 200;
     * DISTRIB 13 400 − 5 600 = 7 800.
     */
    public function testReciprocalServicesTextbookCase(): void
    {
        $result = FullCosts::compute(new FullCostInput(
            [
                new CostCentre('ATELIER', 'Atelier', CostCentreRole::Production, unit: 'heure-machine', quantity: BigDecimal::of('1400')),
                new CostCentre('ADM', 'Administration', CostCentreRole::Auxiliary, ['ENT' => BigDecimal::of(20), 'APPRO' => BigDecimal::of(20), 'ATELIER' => BigDecimal::of(40), 'DISTRIB' => BigDecimal::of(20)]),
                new CostCentre('DISTRIB', 'Distribution', CostCentreRole::Distribution, unit: '100 € de CA', quantity: BigDecimal::of('1340')),
                new CostCentre('ENT', 'Entretien', CostCentreRole::Auxiliary, ['ADM' => BigDecimal::of(10), 'APPRO' => BigDecimal::of(10), 'ATELIER' => BigDecimal::of(60), 'DISTRIB' => BigDecimal::of(20)]),
                new CostCentre('APPRO', 'Approvisionnement', CostCentreRole::Supply, unit: 'kg acheté', quantity: BigDecimal::of('2900')),
            ],
            [
                new PrimaryCharge('606000', 'Achats non stockés', ['ADM' => self::euros('3300'), 'ENT' => self::euros('2000'), 'APPRO' => self::euros('1000'), 'ATELIER' => self::euros('9000'), 'DISTRIB' => self::euros('4000')]),
                new PrimaryCharge('641000', 'Salaires', ['ADM' => self::euros('6000'), 'ENT' => self::euros('3000'), 'APPRO' => self::euros('5000'), 'ATELIER' => self::euros('15000'), 'DISTRIB' => self::euros('6000')]),
            ],
            self::euros('25'),
            [self::product('P', '100', '80', '700', '20', '9900', '5', [new CostMaterial('M1', 'Matière', BigDecimal::of(20), self::euros('4.50'), 'CMUP')], ['APPRO' => '20', 'ATELIER' => '10', 'DISTRIB' => '7'])],
        ));

        self::assertSame(['ADM', 'ENT', 'APPRO', 'ATELIER', 'DISTRIB'], array_map(static fn (CostCentre $centre): string => $centre->code, $result->centres));
        self::assertSame(['ADM = 9 300,00 + 10 % × ENT', 'ENT = 5 000,00 + 20 % × ADM'], self::plain($result->equations));
        self::assertSame(['ADM' => 1000000, 'ENT' => 700000], self::cents($result->solutions));
        self::assertSame(['ADM' => 1000000, 'ENT' => 700000], self::cents($result->auxiliaryTotals));

        $given = array_values(array_filter($result->distribution, static fn ($row): bool => 'given' === $row->kind));
        self::assertSame(['ADM' => -1000000, 'ENT' => 200000, 'APPRO' => 200000, 'ATELIER' => 400000, 'DISTRIB' => 200000], self::cents($given[0]->amounts));
        self::assertSame(['ADM' => 70000, 'ENT' => -700000, 'APPRO' => 70000, 'ATELIER' => 420000, 'DISTRIB' => 140000], self::cents($given[1]->amounts));
        $total = $result->distribution[\count($result->distribution) - 1];
        self::assertSame(['ADM' => 0, 'ENT' => 0, 'APPRO' => 870000, 'ATELIER' => 3220000, 'DISTRIB' => 1340000], self::cents($total->amounts));
        self::assertSame(5430000, $total->total->cents);
        self::assertSame(['APPRO' => 300, 'ATELIER' => 2300, 'DISTRIB' => 1000], self::cents($result->unitCosts));

        $costs = $result->products[0];
        self::assertSame([
            'P.material.M1' => 900000, 'P.supply.APPRO' => 600000, 'P.purchase' => 1500000,
        ], self::lines($costs->purchase));
        self::assertSame([
            'P.materials' => 1500000, 'P.labour' => 1250000, 'P.centre.ATELIER' => 2300000, 'P.production' => 5050000,
        ], self::lines($costs->production));
        self::assertSame(50500, $costs->production[3]->unit?->cents);
        self::assertSame([
            'P.opening' => 990000, 'P.produced' => 5050000, 'P.available' => 6040000, 'P.sold' => 4026640, 'P.closing' => 2013360,
        ], self::lines($costs->stock));
        self::assertSame(50333, $costs->stock[2]->unit?->cents);
        self::assertSame(['P.cppv' => 4026640, 'P.distribution.DISTRIB' => 560000, 'P.cost_price' => 4586640], self::lines($costs->costPrice));
        self::assertSame(57333, $costs->costPrice[2]->unit?->cents);
        self::assertSame(['P.sales' => 5600000, '' => 4586640, 'P.result' => 1013360], self::lines($costs->result));
        self::assertSame(12667, $costs->result[2]->unit?->cents);
        self::assertSame(1013360, $result->totalResult()->cents);

        self::assertSame([[270000, '2000'], [920000, '1000'], [780000, '560']], array_map(static fn ($row): array => [$row->left->cents, (string) $row->units], $result->absorption));

        // What a student fills at « Aucun filet »: the distribution as displayed, the costs of the units of work, every line.
        $cells = array_map(static fn (Money $amount): int => $amount->cents, $result->cells());
        self::assertSame(-1000000, $cells['aux.ADM']);
        self::assertSame(70000, $cells['share.ENT.ADM']);
        self::assertSame(3220000, $cells['total.ATELIER']);
        self::assertArrayNotHasKey('total.ADM', $cells);
        self::assertSame(2300, $cells['uo.ATELIER']);
        self::assertSame(50333, $cells['P.available.unit']);
        self::assertSame(1013360, $cells['P.result']);
        self::assertArrayNotHasKey('', $cells);
    }

    /**
     * Reciprocal services whose solution is not a round figure. ADM = 10 000 + 20 % ENT,
     * ENT = 6 000 + 10 % ADM → 0,98 ADM = 11 200 → ADM = 11 428,571… = 11 428,57,
     * ENT = 6 000 + 1 142,857… = 7 142,857… = 7 142,86.
     * Shares to an auxiliary, rounded half up: ADM → ENT 10 % = 1 142,86; ENT → ADM 20 % = 1 428,57.
     * Each column then gives what it holds: ADM 10 000 + 1 428,57 = 11 428,57, of which 11 428,57 −
     * 1 142,86 = 10 285,71 to the principals at 60/30 = 2/3 and 1/3: 6 857,14 (6 857,14|0) and
     * 3 428,57 (3 428,57|0) - the cents add up; ENT 6 000 + 1 142,86 = 7 142,86, of which 7 142,86 −
     * 1 428,57 = 5 714,29 at 50/30 = 5/8 and 3/8: 3 571,43125 → 3 571,43 and 2 142,85875 → 2 142,85,
     * one cent left to the largest remainder (0,875 of ATELIER… DISTRIB's .875 > ATELIER's .125) →
     * DISTRIB 2 142,86. ATELIER 6 857,14 + 3 571,43 = 10 428,57; DISTRIB 3 428,57 + 2 142,86 = 5 571,43:
     * 16 000,00 in all, the primary charges.
     */
    public function testReciprocalServicesRoundToTheCentAndLoseNone(): void
    {
        $result = FullCosts::compute(new FullCostInput(
            [
                new CostCentre('ADM', 'Administration', CostCentreRole::Auxiliary, ['ENT' => BigDecimal::of(10), 'ATELIER' => BigDecimal::of(60), 'DISTRIB' => BigDecimal::of(30)]),
                new CostCentre('ENT', 'Entretien', CostCentreRole::Auxiliary, ['ADM' => BigDecimal::of(20), 'ATELIER' => BigDecimal::of(50), 'DISTRIB' => BigDecimal::of(30)]),
                new CostCentre('ATELIER', 'Atelier', CostCentreRole::Production),
                new CostCentre('DISTRIB', 'Distribution', CostCentreRole::Distribution),
            ],
            [new PrimaryCharge('606000', 'Charges', ['ADM' => self::euros('10000'), 'ENT' => self::euros('6000')])],
            Money::zero(),
            [],
        ));

        self::assertSame(['ADM' => 1142857, 'ENT' => 714286], self::cents($result->solutions));
        $given = array_values(array_filter($result->distribution, static fn ($row): bool => 'given' === $row->kind));
        self::assertSame(['ADM' => -1142857, 'ENT' => 114286, 'ATELIER' => 685714, 'DISTRIB' => 342857], self::cents($given[0]->amounts));
        self::assertSame(['ADM' => 142857, 'ENT' => -714286, 'ATELIER' => 357143, 'DISTRIB' => 214286], self::cents($given[1]->amounts));
        self::assertSame(['ATELIER' => 1042857, 'DISTRIB' => 557143], self::cents($result->totals));
        self::assertSame(['ATELIER' => null, 'DISTRIB' => null], $result->unitCosts);
    }

    public function testRefusesWhatCannotBeCalculated(): void
    {
        $auxiliary = static fn (array $key): CostCentre => new CostCentre('ADM', 'Administration', CostCentreRole::Auxiliary, array_map(static fn (string $rate): BigDecimal => BigDecimal::of($rate), $key));
        $atelier = new CostCentre('ATELIER', 'Atelier', CostCentreRole::Production, unit: 'heure', quantity: BigDecimal::of(10));
        $refusals = [
            'La clé du centre auxiliaire ADM fait 90 %' => [[$auxiliary(['ATELIER' => '90']), $atelier], []],
            'ne se répartit pas sur lui-même' => [[$auxiliary(['ADM' => '10', 'ATELIER' => '90']), $atelier], []],
            'nomme POSE, qui n’est pas un centre' => [[$auxiliary(['POSE' => '100']), $atelier], []],
            'consomme des unités d’œuvre du centre DISTRIB, qui n’a pas de nombre' => [[$atelier, new CostCentre('DISTRIB', 'Distribution', CostCentreRole::Distribution)], [self::product('P', '1', '1', '10', '0', '0', '0', [], ['DISTRIB' => '1'])]],
            'vend 3 unités : le stock initial et la production n’en donnent que 2' => [[$atelier], [self::product('P', '1', '3', '10', '1', '5', '0', [], [])]],
        ];
        foreach ($refusals as $message => [$centres, $products]) {
            try {
                FullCosts::compute(new FullCostInput($centres, [], Money::zero(), $products));
                self::fail('Refused: '.$message);
            } catch (CostStudyRefused $refused) {
                self::assertStringContainsString($message, str_replace("\u{00A0}", ' ', $refused->getMessage()));
            }
        }
    }

    public function testAuxiliariesGivingAllToEachOtherHaveNoSolution(): void
    {
        $this->expectException(CostStudyRefused::class);
        ReciprocalServices::solve(['A' => BigDecimal::of(100), 'B' => BigDecimal::of(50)], ['A' => ['B' => BigDecimal::of(100)], 'B' => ['A' => BigDecimal::of(100)]]);
    }

    public function testCentreGivingNothingToAPrincipalIsRefused(): void
    {
        $this->expectExceptionMessage('ne donne rien aux centres principaux');
        FullCosts::compute(new FullCostInput([
            new CostCentre('ADM', 'Administration', CostCentreRole::Auxiliary, ['ENT' => BigDecimal::of(100)]),
            new CostCentre('ENT', 'Entretien', CostCentreRole::Auxiliary, ['ADM' => BigDecimal::of(50), 'ATELIER' => BigDecimal::of(50)]),
            new CostCentre('ATELIER', 'Atelier', CostCentreRole::Production),
        ], [], Money::zero(), []));
    }

    /**
     * @param list<CostMaterial>    $materials
     * @param array<string, string> $units
     */
    private static function product(string $code, string $produced, string $sold, string $price, string $openingQuantity, string $openingValue, string $hours, array $materials, array $units): CostProduct
    {
        return new CostProduct($code, 'Produit '.$code, BigDecimal::of($produced), BigDecimal::of($sold), self::euros($price), BigDecimal::of($openingQuantity), self::euros($openingValue), BigDecimal::of($hours), $materials, array_map(static fn (string $quantity): BigDecimal => BigDecimal::of($quantity), $units));
    }

    private static function euros(string $euros): Money
    {
        return Money::euros($euros);
    }

    /**
     * @param array<string, Money|null> $amounts
     *
     * @return array<string, int|null>
     */
    private static function cents(array $amounts): array
    {
        return array_map(static fn (?Money $amount): ?int => $amount?->cents, $amounts);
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
            $cents[$line->id] = $line->amount->cents;
        }

        return $cents;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function plain(array $texts): array
    {
        return array_map(static fn (string $text): string => str_replace(["\u{00A0}", "\u{202F}"], ' ', $text), $texts);
    }
}
