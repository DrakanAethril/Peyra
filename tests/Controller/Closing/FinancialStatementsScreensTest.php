<?php

declare(strict_types=1);

namespace App\Tests\Controller\Closing;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Exercises;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Immobilisations et clôture › États financiers (step 3.6) on a template of the common library at its
 * date, the 15/03/2026, under the PCG 2026: the opening (bank 10 000,00, supplier 2 400,00, capital
 * 7 600,00), a purchase of 3 465,10 + VAT 693,02 and a sale of 5 000,00 + VAT 1 000,00 - a result of
 * 1 534,90 -, and an exercise 2025 whose one entry (a sale of 500,00 cashed) gives the comparative.
 */
final class FinancialStatementsScreensTest extends WebTestCase
{
    use BuildsLedger;
    use SignsIn;

    public function testTheBalanceSheetBalancesBesideThePreviousExercise(): void
    {
        [$client, $dossier] = $this->dossier();

        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/closing/statements');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Bilan au 15/03/2026');
        $main = self::text($crawler->filter('main')->text());
        // Assets: bank 10 000,00 + customer 6 000,00 + VAT 693,02, no depreciation; liabilities: capital 7 600,00,
        // result 1 534,90, suppliers 6 558,12, VAT 1 000,00.
        self::assertStringContainsString('Total général de l’actif (I à VII) 16 693,02 0,00 16 693,02 500,00', $main);
        self::assertStringContainsString('Résultat de l’exercice (bénéfice ou perte) 1 534,90 500,00', $main);
        self::assertStringContainsString('comparé à l’exercice 2025', $main);
        self::assertStringContainsString('Bilan équilibré · 16 693,02', self::text($crawler->filter('.px-statusbar')->text()));

        // From the post to its accounts, from the account to its entries.
        $client->click($crawler->filter('a.px-table__drill[href*="/posts/BM"]')->first()->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Disponibilités');
        self::assertSelectorExists('a[href^="/d/'.$dossier->getId().'/accounting/consultation?"][href*="account=512000"][href*="from=2026-01-01"][href*="to=2026-03-15"]');
        self::assertStringContainsString('512000 Banques Brut 10 000,00 500,00', self::text($client->getCrawler()->filter('tbody')->text()));
    }

    public function testTheIncomeStatementTheBalancesTheAnnexeAndThePlaquette(): void
    {
        [$client, $dossier] = $this->dossier();
        $base = '/d/'.$dossier->getId().'/closing/statements';

        $crawler = $client->request('GET', $base.'/income');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Bénéfice ou perte (total des produits - total des charges) 1 534,90 500,00', self::text($crawler->filter('main')->text()));

        $crawler = $client->request('GET', $base.'/intermediate');
        self::assertStringContainsString('Résultat de l’exercice 1 534,90 500,00', self::text($crawler->filter('main')->text()));

        // Debit balances: bank 10 000,00, customer 6 000,00, VAT 693,02, purchase 3 465,10.
        $crawler = $client->request('GET', $base.'/trial-balance');
        self::assertStringContainsString('Total général 20 158,12 20 158,12', self::text($crawler->filter('main')->text()));

        $crawler = $client->request('GET', $base.'/annex');
        $annex = implode("\n", $crawler->filter('main tr')->each(static fn (Crawler $row): string => self::text(implode(' ', $row->filter('th, td')->each(static fn (Crawler $cell): string => $cell->text())))));
        self::assertStringContainsString('Créances clients et comptes rattachés 6 000,00 6 000,00 0,00', $annex);
        self::assertStringContainsString('Dettes fournisseurs et comptes rattachés 6 558,12 6 558,12 0,00', $annex);

        // Validated entries only: the sale stays in the brouillard.
        $crawler = $client->request('GET', $base.'/income?scope=validated');
        self::assertStringContainsString('Bénéfice ou perte (total des produits - total des charges) − 3 465,10', self::text($crawler->filter('main')->text()));

        $client->request('GET', $base.'.pdf');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    public function testADossierOnTheEarlierChartHasNoStatements(): void
    {
        [$client, $dossier] = $this->dossier();
        $dossier->usesChart('pcg-anterieur');
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->request('GET', '/d/'.$dossier->getId().'/closing/statements');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Non disponible pour ce plan comptable');
        $client->request('GET', '/d/'.$dossier->getId().'/closing/statements.pdf');
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array{KernelBrowser, Dossier} */
    private function dossier(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $dossier = $this->ledgerDossier();
        static::getContainer()->get(Exercises::class)->open($dossier, '2025', new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->entry($dossier, 'OD', '2025-06-30', 'OD-2025', ['512000 D 500.00', '706000 C 500.00'], true, 'Vente 2025');
        $this->entry($dossier, 'AN', '2026-01-01', 'AN-2026', ['512000 D 10000.00', '401000/F0001 C 2400.00', '101300 C 7600.00'], true, 'Ouverture');
        $this->entry($dossier, 'ACH', '2026-01-08', 'FA-2601-0012', ['607000 D 3465.10', '445660 D 693.02', '401000/F0001 C 4158.12'], true, 'Facture Scierie');
        $this->entry($dossier, 'VTE', '2026-02-10', 'FV-0001', ['411000/C0019 D 6000.00', '706000 C 5000.00', '445710 C 1000.00'], false, 'Vente Girard');
        static::getContainer()->get(DossierContext::class)->leave();

        return [$client, $dossier];
    }

    /** The text as read, narrow and plain no-break spaces as spaces, runs of white space as one. */
    private static function text(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', str_replace(["\u{202F}", "\u{00A0}"], ' ', $text));
    }
}
