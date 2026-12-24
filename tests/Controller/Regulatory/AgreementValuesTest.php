<?php

declare(strict_types=1);

namespace App\Tests\Controller\Regulatory;

use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The conventions' clauses under Paramètres › Paramètres réglementaires (lot 9, step 9A.2): the
 * domain `agreement`, filtered by convention, corrected by an administrator through the screen every
 * value has - within the form its clause type checks.
 */
final class AgreementValuesTest extends WebTestCase
{
    use SignsIn;

    public function testTheDomainListsTheClausesFilteredByConvention(): void
    {
        $client = $this->installed($this->signedIn('prof.durand'));

        // A hundred rows a page: the conventions' values no longer fit in the fifty shown by default.
        $crawler = $client->request('GET', '/teacher/regulatory?year=2026&domain=agreement&per=100');
        self::assertResponseIsSuccessful();
        $chips = $crawler->filter('.px-filters a')->each(static fn ($a): string => trim(preg_replace('/\s+/u', ' ', $a->text()) ?? ''));
        self::assertContains('Conventions collectives · 60', $chips);
        self::assertContains('IDCC 3222 · Menuiseries, charpentes et constructions industrialisées · 13', $chips);
        // In 2026: the three grids of minimum wages (1 March 2025, 1 May 2026, 1 September 2026) and ten other clauses, 787's ten, 1486's fourteen, 1979's thirteen and 2216's ten.
        self::assertCount(60, $crawler->filter('tbody tr'), "13 of 3222, 10 of 787 (two accords of the point, eight other clauses), 14 of 1486 (two rates of provident, twelve other clauses, the apprentices' pay among them), 13 of 1979 (two grids, eleven other clauses), 10 of 2216 (two grids, eight other clauses).");
        self::assertStringContainsString('agreement.idcc_3222.', $crawler->filter('tbody')->text());
        self::assertStringContainsString('agreement.idcc_0787.', $crawler->filter('tbody')->text());

        $crawler = $client->request('GET', '/teacher/regulatory?year=2026&domain=agreement&idcc=3222&q=minima');
        self::assertCount(3, $crawler->filter('tbody tr'));
        $crawler = $client->request('GET', '/teacher/regulatory?year=2025&domain=agreement&idcc=3222');
        self::assertCount(11, $crawler->filter('tbody tr'), 'In 2025, the grid of 1 March 2025 only.');

        // Outside its domain, no convention chip is drawn and the filter is ignored.
        $crawler = $client->request('GET', '/teacher/regulatory?year=2026&domain=social&idcc=3222');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('IDCC 3222', $crawler->filter('.px-filters')->text());
        self::assertStringNotContainsString('agreement.', $crawler->filter('tbody')->text());
    }

    public function testAClauseSheetSaysWhichConventionInstalledIt(): void
    {
        $client = $this->installed($this->signedIn('prof.durand'));

        $crawler = $client->request('GET', '/teacher/regulatory/agreement.idcc_3222.holiday_bonus');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Conventions collectives', $crawler->filter('.px-facts')->text());
        self::assertStringContainsString('Convention IDCC 3222', $crawler->filter('tbody')->text());
    }

    public function testAnAdministratorCorrectsAClauseOnlyWithinItsForm(): void
    {
        $client = $this->installed($this->signedIn('prof.martin'));

        $crawler = $client->request('GET', '/teacher/regulatory/agreement.idcc_3222.holiday_bonus/new');
        self::assertResponseIsSuccessful();
        $leaves = [];
        foreach ($crawler->filter('input[name^="leaf["]')->each(static fn ($input): string => (string) $input->attr('value')) as $index => $value) {
            $leaves[$index] = $value;
        }
        $paidWith = array_search('leave_taken', $leaves, true);
        self::assertIsInt($paidWith);

        $client->submit($crawler->filter('#regulatory-form')->form(), ['effective_from' => '2027-01-01', 'leaf' => array_replace($leaves, [$paidWith => 'in_june'])]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.px-alert', 'Cette valeur ne respecte pas la forme de sa clause : value.paid_with : forme pas encore construite « in_june ».');

        $crawler = $client->request('GET', '/teacher/regulatory/agreement.idcc_3222.holiday_bonus/new');
        $client->submit($crawler->filter('#regulatory-form')->form(), ['effective_from' => '2027-01-01', 'leaf' => array_map(static fn (string $leaf): string => '20' === $leaf ? '25' : $leaf, $leaves)]);
        self::assertResponseRedirects('/teacher/regulatory/agreement.idcc_3222.holiday_bonus');
    }

    private function installed(KernelBrowser $client): KernelBrowser
    {
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));

        return $client;
    }

    private function signedIn(string $login): KernelBrowser
    {
        $client = self::createClient();
        $this->submitLogin($client, $login);
        self::assertResponseRedirects();

        return $client;
    }
}
