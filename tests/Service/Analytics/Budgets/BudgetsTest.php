<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics\Budgets;

use App\Entity\Analytics\Budget;
use App\Entity\Dossier\Dossier;
use App\Service\Analytics\Budgets\BudgetReader;
use App\Service\Analytics\Budgets\Budgets;
use App\Service\Inventory\ArticleDraft;
use App\Service\Inventory\ArticleSheet;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The door of the budgets and their reading (step 5.3): every field checked before anything is
 * saved, the hypotheses read back into the pure calculation, a budget whose months change keeping
 * its monthly quantities.
 */
final class BudgetsTest extends KernelTestCase
{
    use BuildsLedger;

    public function testWhatASaveRefuses(): void
    {
        [, $budget] = $this->budget();
        $door = self::getContainer()->get(Budgets::class);

        self::assertSame([
            'months' => 'Un budget couvre de 1 à 12 mois.',
            'forecast.seasons' => 'Choisissez le nombre de saisons par an.',
            'forecast.observations' => 'L’observation n° 2 est négative : des ventes ne le sont pas.',
        ], $door->saveForecast($budget, ['label' => 'Budget', 'firstMonth' => '2027-01', 'months' => '13', 'comment' => ''], ['firstYear' => '2023', 'seasons' => '3', 'basis' => 'trend', 'observations' => "100\n-5", 'horizon' => '4'], 'test'));
        self::assertSame([
            'product.0.article' => 'XX01 n’est pas un article du dossier.',
            'product.0.price' => 'Saisissez le prix de vente unitaire hors taxes.',
            'product.0.s1' => 'La quantité vendue : Ce nombre n’est pas lisible. Écrivez par exemple 6,90.',
            'product.2.article' => 'PF01 est déjà nommé plus haut.',
            'product.2.materials' => 'MP99 n’est pas un article du dossier.',
        ], $door->saveProducts($budget, [
            ['article' => 'xx01', 'price' => '', 's0' => '3', 's1' => 'trois'],
            ['article' => 'PF01', 'price' => '5000'],
            ['article' => 'PF01', 'price' => '5000', 'materials' => 'MP99:2'],
        ], '', 'test'));
        self::assertSame([
            'material.0.delay' => 'Le délai de livraison est un nombre de jours, de 0 à 365.',
            'material.0.rate' => 'Le taux de possession est un pourcentage de 0 à 100.',
            'material.0.quantity' => 'La quantité commandée est positive ; laissez-la vide pour celle du modèle de Wilson.',
        ], $door->saveMaterials($budget, [['article' => 'MP01', 'price' => '400', 'delay' => '400', 'rate' => '120', 'quantity' => '0']], '', 'test'));
        self::assertSame([], $budget->getProducts(), 'Nothing is saved while a field is wrong.');
        self::assertSame([], $budget->getForecast()['observations']);
    }

    /**
     * The textbook case of BudgetPlanTest, typed through the door: PF01 sells 100, 120, 150 at
     * 50,00 (sales 5 000, 6 000, 7 500), produced 110, 130, 135; MP01's needs 220, 260, 270 (750).
     * Brought to three months, then to two: February's quantities are kept, March's dropped.
     */
    public function testTheHypothesesAreReadBack(): void
    {
        [, $budget] = $this->budget();
        $door = self::getContainer()->get(Budgets::class);
        self::assertSame([], $door->saveProducts($budget, [
            ['article' => 'pf01', 'price' => '5000', 'initial' => '20', 'materials' => 'mp01:2', 's0' => '100', 's1' => '120', 's2' => '150', 'f0' => '30', 'f1' => '40', 'f2' => '25'],
        ], 'Lecture', 'test'));
        self::assertSame([], $door->saveMaterials($budget, [['article' => 'MP01', 'price' => '400', 'initial' => '500', 'safety' => '100', 'delay' => '10', 'orderCost' => '6000', 'rate' => '12 %', 'quantity' => '600']], 'Lecture', 'test'));
        self::assertSame('MP01:2', $budget->getProducts()[0]['materials']);
        self::assertSame('12', $budget->getMaterials()[0]['rate']);
        self::assertSame('Lecture', $budget->getComment());

        $reader = self::getContainer()->get(BudgetReader::class);
        $plan = $reader->calculate($budget)['plan'];
        self::assertNotNull($plan);
        self::assertSame([500_000, 600_000, 750_000], array_map(static fn ($amount): int => $amount->cents, $plan->products[0]->amounts));
        self::assertSame(['110', '130', '135'], array_map('strval', $plan->products[0]->production));
        self::assertSame(['220', '260', '270'], array_map('strval', $plan->needs[0]->needs));
        self::assertSame('Matière test', $plan->needs[0]->label);

        self::assertSame([], $door->saveForecast($budget, ['label' => 'Budget', 'firstMonth' => '2027-01', 'months' => '2', 'comment' => ''], ['firstYear' => '2025', 'seasons' => '1', 'basis' => 'trend', 'observations' => '200; 230; 250,5', 'horizon' => '1'], 'test'));
        $calculation = $reader->calculate($budget);
        self::assertSame(['100', '120'], array_map('strval', $calculation['plan']?->products[0]->product->sales ?? []));
        self::assertSame(['200', '230', '250.5'], $budget->getForecast()['observations']);
        self::assertNotNull($calculation['forecast']);
    }

    public function testWhatTheFinanceStepsRefuse(): void
    {
        [, $budget] = $this->budget();
        $door = self::getContainer()->get(Budgets::class);

        self::assertSame([
            'collection' => 'Les délais d’encaissement des ventes font 100 % à eux trois.',
            'opening' => "Le bilan d’ouverture ne s’équilibre pas : actif 1\u{202F}000,00, passif 900,00.",
            'line.receivables' => 'L’échéancier dépasse le poste du bilan d’ouverture (0,00).',
            'investment.0.date' => 'Saisissez une date d’acquisition comprise dans le budget.',
            'investment.0.years' => 'La durée d’amortissement est un nombre d’années, de 1 à 50.',
        ], $door->saveCash($budget, ['vatRate' => '20', 'collection0' => '50', 'collection1' => '40', 'payment0' => '100'], ['cash' => '100000', 'equity' => '90000'], ['receivables.0' => '100'], [['label' => 'Machine', 'date' => '2027-06-01', 'amount' => '100000', 'years' => '0']], '', 'test'));
        self::assertSame(['taxRate' => 'Le taux de l’impôt sur les bénéfices : un pourcentage de 0 à 100.'], $door->saveStatements($budget, [], '120', '', 'test'));
        self::assertSame([
            'months' => 'Analysez de 1 à 3 mois.',
            'element.0.normal' => 'Un centre demande son activité normale.',
            'article' => 'Nommez le produit dont les coûts sont analysés.',
        ], $door->saveVariances($budget, '4', [], '', '10', [['label' => 'Atelier', 'kind' => 'centre', 'stdPrice' => '4000']], '', 'test'));
        self::assertSame([], $budget->getFinance()['collection'], 'Nothing is saved while a field is wrong.');
    }

    /**
     * The textbook products of the case below, then the finance steps typed through the door: VAT
     * 20 %, sales collected 40 % the same month and 60 % the next, materials paid the next month, an
     * opening of 3 000,00 of cash for as much equity. January's sales of 5 000,00 collect 1 000,00 of
     * VAT and 2 400,00 the same month; the balance sheet balances; the variances read the budget's
     * first month (100 at 50,00) against 90 sold for 4 600,00: price 4 600 − 4 500 = +100. The
     * machine of 12 000,00 bought in February is paid 14 400,00 that month.
     */
    public function testTheFinanceStepsAreReadBack(): void
    {
        [, $budget] = $this->budget();
        $door = self::getContainer()->get(Budgets::class);
        self::assertSame([], $door->saveProducts($budget, [
            ['article' => 'PF01', 'price' => '5000', 'initial' => '20', 'materials' => 'MP01:2', 's0' => '100', 's1' => '120', 's2' => '150', 'f0' => '30', 'f1' => '40', 'f2' => '25'],
        ], '', 'test'));
        self::assertSame([], $door->saveMaterials($budget, [['article' => 'MP01', 'price' => '400', 'initial' => '500', 'safety' => '100', 'delay' => '10', 'orderCost' => '6000', 'rate' => '12', 'quantity' => '600']], '', 'test'));
        self::assertSame([], $door->saveCash($budget, ['vatRate' => '20', 'collection0' => '40', 'collection1' => '60', 'payment1' => '100'], ['cash' => '300000', 'equity' => '300000'], ['personnel.0' => '100000'], [['label' => 'Machine', 'date' => '2027-02-10', 'amount' => '1200000', 'years' => '5']], '', 'test'));
        self::assertSame([], $door->saveStatements($budget, ['PF01' => '3000'], '25', '', 'test'));
        self::assertSame([], $door->saveVariances($budget, '1', [['article' => 'pf01', 'quantity' => '90', 'revenue' => '460000']], '', '', [], '', 'test'));
        self::assertSame(['vatRate' => '20', 'collection' => ['40', '60', '0'], 'payment' => ['0', '100', '0']], array_intersect_key($budget->getFinance(), ['vatRate' => 1, 'collection' => 1, 'payment' => 1]));

        $calculation = self::getContainer()->get(BudgetReader::class)->calculate($budget);
        self::assertNull($calculation['cashRefusal']);
        $cash = $calculation['cash'] ?? throw new \LogicException('Calculated.');
        self::assertSame(100_000, $cash->vat['collected'][0]->cents);
        self::assertSame(240_000, $cash->receipts['sales'][0]->cents);
        self::assertSame([0, 1_440_000, 0], array_map(static fn ($m): int => $m->cents, $cash->payments['investments']), 'The machine, 12 000,00 HT, is paid 14 400,00 in February.');
        self::assertTrue($calculation['statements']?->balanced());
        self::assertSame(10_000, $calculation['sales']?->turnover['unit']->cents);
    }

    public function testTrackingRefusesAnUnknownSection(): void
    {
        [, $budget] = $this->budget();
        $door = self::getContainer()->get(Budgets::class);
        self::assertSame([], $door->saveProducts($budget, [['article' => 'PF01', 'price' => '5000']], '', 'test'));
        self::assertSame(['section.PF01' => 'NOPE n’est pas une section analytique du dossier.'], $door->saveTracking($budget, ['PF01' => 'nope'], '', 'test'));
        self::assertSame([], $door->saveTracking($budget, ['PF01' => ''], '', 'test'));
        self::assertSame([], $budget->getTracking());
    }

    /** @return array{0: Dossier, 1: Budget} */
    private function budget(): array
    {
        $dossier = $this->ledgerDossier();
        $this->article($dossier, 'PF01', 'Produit test');
        $this->article($dossier, 'MP01', 'Matière test');
        $created = self::getContainer()->get(Budgets::class)->create($dossier, 'Budget', '2027-01', '3', 'test');

        return [$dossier, $created['budget'] ?? throw new \LogicException(implode(' ', $created['errors']))];
    }

    private function article(Dossier $dossier, string $code, string $designation): void
    {
        $sheet = self::getContainer()->get(ArticleSheet::class);
        $draft = new ArticleDraft();
        $draft->code = $code;
        $draft->designation = $designation;
        $draft->unit = 'pièce';
        $draft->vatRate = '20';
        $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
