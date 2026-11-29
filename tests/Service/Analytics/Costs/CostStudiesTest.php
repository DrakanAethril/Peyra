<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Costs;

use App\Entity\Analytics\CostStudy;
use App\Entity\Dossier\Dossier;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Analytics\Costs\CostQuantities;
use App\Service\Analytics\Costs\CostStudies;
use App\Service\Analytics\Costs\FullCostReader;
use App\Service\Shared\Money;
use App\Tests\Support\BuildsLedger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The door of the cost studies and their reading of the dossier (step 5.2): every field checked
 * before anything is saved, the primary distribution read from the analytic balance less the
 * direct charges, an axis a study names kept from deletion.
 */
final class CostStudiesTest extends KernelTestCase
{
    use BuildsLedger;

    public function testWhatASaveRefuses(): void
    {
        [, $study] = $this->study();
        $errors = self::getContainer()->get(CostStudies::class)->save($study, self::fields(['directAccounts' => '601 7', 'labourRate' => null, 'end' => '2025-12-31']), [
            ['section' => 'ADMINISTRATION', 'role' => 'auxiliary', 'key' => 'ATELIER:90', 'unit' => '', 'quantity' => ''],
            ['section' => 'ATELIER', 'role' => 'production', 'key' => '', 'unit' => 'heure', 'quantity' => '-3'],
        ], [
            ['article' => 'XX01', 'produced' => '1', 'sold' => 'beaucoup', 'price' => '', 'hours' => '', 'materials' => 'MP004', 'units' => 'POSE:2'],
        ], 'test');

        self::assertSame([
            'periodEnd' => 'La période finit après son premier jour.',
            'directAccounts' => '« 7 » n’est pas un début de compte de charges : écrivez par exemple 601 602 641.',
            'labourRate' => 'Saisissez le coût horaire de la main-d’œuvre directe (0 s’il n’y en a pas).',
            'centre.ADMINISTRATION.key' => 'La clé répartit 100 % des charges du centre.',
            'centre.ATELIER.quantity' => 'Le nombre d’unités d’œuvre est positif.',
            'product.0.article' => 'XX01 n’est pas un article du dossier.',
            'product.0.sold' => 'Ce nombre n’est pas lisible. Écrivez par exemple 6,90.',
            'product.0.price' => 'Saisissez le prix de vente unitaire.',
            'product.0.materials' => '« MP004 » ne se lit pas : écrivez CODE:quantité, par exemple MP004:12,4.',
            'product.0.units' => 'POSE n’est pas une section de l’axe CENTRES.',
        ], $errors);
        self::assertSame([], $study->getCentres(), 'Nothing is saved while a field is wrong.');
    }

    /**
     * A purchase of 3 465,10 on 607000, ventilated by default ATELIER 80 % (2 772,08) and
     * ADMINISTRATION 20 % (693,02); ADMINISTRATION gives everything to ATELIER: 3 465,10.
     */
    public function testTheStudyReadsTheAnalyticBalanceLessTheDirectCharges(): void
    {
        [$dossier, $study] = $this->study();
        $door = self::getContainer()->get(CostStudies::class);
        $centres = [
            ['section' => 'ADMINISTRATION', 'role' => 'auxiliary', 'key' => 'ATELIER', 'unit' => '', 'quantity' => ''],
            ['section' => 'ATELIER', 'role' => 'production', 'key' => '', 'unit' => 'heure', 'quantity' => '100'],
        ];
        self::assertSame([], $door->save($study, self::fields([]), $centres, [], 'test'));
        self::assertSame('ATELIER', $study->getCentres()[0]['key']);
        $reader = self::getContainer()->get(FullCostReader::class);

        $result = $reader->calculate($study)['result'];
        self::assertNotNull($result);
        self::assertSame('607000', '' === $result->distribution[0]->label ? null : substr($result->distribution[0]->source, -6));
        self::assertSame([277_208, 69_302], [$result->distribution[0]->amounts['ATELIER']?->cents, $result->distribution[0]->amounts['ADMINISTRATION']?->cents]);
        self::assertSame(['ATELIER' => 346_510], array_map(static fn (Money $total): int => $total->cents, $result->totals));
        self::assertSame(3_465, $result->unitCosts['ATELIER']?->cents);

        // 607 named a direct charge: nothing is left to distribute.
        self::assertSame([], $door->save($study, self::fields(['directAccounts' => '607']), $centres, [], 'test'));
        $result = $reader->calculate($study)['result'];
        self::assertNotNull($result);
        self::assertSame(['ATELIER' => 0], array_map(static fn (Money $total): int => $total->cents, $result->totals));

        self::assertSame('Une étude de coûts porte sur cet axe : supprimez-la d’abord.', self::getContainer()->get(AnalyticStructure::class)->deletionRefusal($study->getAxis()));
        self::assertSame($dossier, $study->getDossier());
    }

    /**
     * The partial hypotheses (step 5.2b), refused whole while one is wrong, then read with the full
     * costs. ATELIER 3 465,10, 25 % variable: 866,275 = 866,28 variable, 2 598,82 fixed; 100 hours for
     * a normal 125: coefficient 0,8, 2 598,82 × 0,8 = 2 079,056 = 2 079,06 imputed, −519,76 of
     * under-activity, (866,28 + 2 079,06) ÷ 100 = 29,4534 = 29,45 an hour.
     */
    public function testThePartialHypotheses(): void
    {
        [, $study] = $this->study();
        $door = self::getContainer()->get(CostStudies::class);
        self::assertSame([], $door->save($study, self::fields([]), [
            ['section' => 'ADMINISTRATION', 'role' => 'auxiliary', 'key' => 'ATELIER', 'unit' => '', 'quantity' => ''],
            ['section' => 'ATELIER', 'role' => 'production', 'key' => '', 'unit' => 'heure', 'quantity' => '100'],
        ], [], 'test'));

        self::assertSame([
            'partial.centre.ATELIER.variable' => 'La part variable est un pourcentage de 0 à 100.',
            'partial.centre.ATELIER.normal' => 'L’activité normale est un nombre d’unités d’œuvre positif.',
        ], $door->savePartial($study, [['section' => 'ATELIER', 'variable' => '120', 'normal' => '-5']], [], '', 'test'));
        self::assertSame([], $study->getPartial()['centres'], 'Nothing is saved while a field is wrong.');

        self::assertSame([], $door->savePartial($study, [['section' => 'ATELIER', 'variable' => '25 %', 'normal' => '125,0'], ['section' => 'NOWHERE', 'variable' => '10']], [['article' => 'PF001', 'specific' => '100']], 'Lecture', 'test'));
        self::assertSame(['centres' => ['ATELIER' => ['variable' => '25', 'normal' => '125']], 'products' => []], $study->getPartial());
        self::assertSame('Lecture', $study->getComment());

        $calculation = self::getContainer()->get(FullCostReader::class)->calculate($study);
        $partial = $calculation['partial'];
        self::assertNotNull($partial);
        self::assertNull($calculation['partialRefusal']);
        self::assertSame([86_628, 259_882], [$partial->rational[0]->split->variable->cents, $partial->fixedTotal->cents]);
        self::assertSame(['0.8000', 207_906, -51_976, 2_945], [(string) $partial->rational[0]->coefficient, $partial->rational[0]->imputedFixed->cents, $partial->rational[0]->difference->cents, $partial->rational[0]->unitCost?->cents]);
        self::assertNull($partial->threshold, 'No product: no sales, no threshold.');
        self::assertSame(207_906, $partial->cells()['rational.ATELIER.imputed_fixed']->cents);
    }

    public function testQuantitiesAreWrittenBackTheSameWay(): void
    {
        self::assertSame('MP004:12,4 ATELIER:9', CostQuantities::text(' mp004:12.40  atelier:9,0 '));
        self::assertSame('MP004 est nommé deux fois.', CostQuantities::parse('MP004:1 MP004:2')['error']);
        self::assertSame('La quantité de MP004 est positive.', CostQuantities::parse('MP004:0')['error']);
    }

    /** @return array{0: Dossier, 1: CostStudy} */
    private function study(): array
    {
        $dossier = $this->ledgerDossier();
        $container = self::getContainer();
        $structure = $container->get(AnalyticStructure::class);
        self::assertSame([], $structure->createAxis($dossier, 'CENTRES', 'Centres', 'test'));
        $centres = $container->get(AnalyticAxisRepository::class)->findOneBy(['code' => 'CENTRES']) ?? throw new \LogicException('CENTRES');
        self::assertSame([], $structure->createSection($centres, 'ATELIER', 'Atelier', 'test'));
        self::assertSame([], $structure->createSection($centres, 'ADMINISTRATION', 'Administration', 'test'));
        $container->get(Ledger::class)->draft($dossier, new EntryDraft('ACH', new \DateTimeImmutable('2026-01-08'), 'FA-1', 'Achat', [
            new EntryLineDraft('607000', '', '', Money::euros('3465.10'), null, null, 'ATELIER:80 ADMINISTRATION:20'),
            new EntryLineDraft('401000', 'F0001', '', null, Money::euros('3465.10')),
        ]), 'test');
        $created = $container->get(CostStudies::class)->create($dossier, 'Coûts de janvier', $centres, '2026-01-01', '2026-01-31', 'test');

        return [$dossier, $created['study'] ?? throw new \LogicException(implode(' ', $created['errors']))];
    }

    /**
     * @param array<string, string|int|null> $override
     *
     * @return array{label: string, start: string, end: string, directAccounts: string, labourRate: ?int, comment: string}
     */
    private static function fields(array $override): array
    {
        $fields = ['label' => 'Coûts de janvier', 'start' => '2026-01-01', 'end' => '2026-01-31', 'directAccounts' => '', 'labourRate' => 0, 'comment' => ''];
        foreach ($override as $key => $value) {
            $fields[$key] = $value;
        }

        /* @var array{label: string, start: string, end: string, directAccounts: string, labourRate: ?int, comment: string} $fields */
        return $fields;
    }
}
