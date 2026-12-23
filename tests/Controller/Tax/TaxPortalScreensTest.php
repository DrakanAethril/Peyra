<?php

declare(strict_types=1);

namespace App\Tests\Controller\Tax;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Identity\SchoolClasses;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fiscalité › Portail fiscal (simulé) through HTTP (step 3.2): ines.morel's dossier on 15/03/2026, at
 * the default level (« Avertissements »: she types her CA3). January (VAT due 200) is filed after its
 * deadline of 19/02 and paid; February's credit carried does not match January's and is rejected;
 * March is not over. The fiscal calendar reads it all at the dossier's date; her teacher sees the
 * filing in Classe › Déclarations and compares it with the books, which the student never does.
 */
final class TaxPortalScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testFilingPayingTheCalendarAndTheTeachersComparison(): void
    {
        [$client, $dossier, $class] = $this->school();

        $this->prepare($client, $dossier, '2026-01-01', ['base_A1' => '1000', 'base_08' => '1000', 'tax_08' => '200']);
        $client->request('GET', $this->url($dossier, '/tax/portal'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Simulation : rien n’est transmis');
        self::assertSelectorTextContains('main', 'Janvier 2026 19/02/2026 Télédéclarer');

        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-01-01'));
        self::assertSelectorTextContains('main', 'échéance le 19/02/2026');
        $token = (string) $crawler->filter('form.px-confirmbar input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/portal/vat/2026-01-01'), ['_token' => $token]);
        self::assertResponseRedirects($this->url($dossier, '/tax/portal/vat/2026-01-01/receipt'));
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('main', 'Déclaration reçue le 15/03/2026 et enregistrée sous le n° CA3-2026-000001.');
        self::assertSelectorTextContains('main', 'après l’échéance du 19/02/2026');
        $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-01-01'));
        self::assertResponseRedirects($this->url($dossier, '/tax/portal/vat/2026-01-01/receipt'), null, 'One filing per return.');

        $ca3 = $client->request('GET', $this->url($dossier, '/tax/vat/2026-01-01/ca3'));
        self::assertSelectorTextContains('main', 'Déclaration déposée sur le portail fiscal : elle ne se modifie plus.');
        self::assertCount(0, $ca3->filter('button[value="prepare"]'), 'No more « Préparer ».');
        $client->request('POST', $this->url($dossier, '/tax/vat/2026-01-01/ca3'), ['_token' => (string) $ca3->filter('#vat-ca3 input[name="_token"]')->attr('value'), 'action' => 'save', 'base_08' => '2000', 'tax_08' => '400']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'elle ne se modifie plus');

        $payToken = (string) $crawler->filter('form[action$="/payment"] input[name="_token"]')->attr('value');
        $client->request('POST', $this->url($dossier, '/tax/portal/vat/2026-01-01/payment'), ['_token' => $payToken]);
        self::assertResponseRedirects($this->url($dossier, '/tax/portal/vat/2026-01-01/receipt'));
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Télépaiement de 200 € ordonné le 15/03/2026.');
        self::assertSelectorTextContains('main', 'Télépaiement de 200 € ordonné le 15/03/2026, après l’échéance du 19/02/2026');
        $client->request('POST', $this->url($dossier, '/tax/portal/vat/2026-01-01/payment'), ['_token' => $payToken]);
        self::assertResponseStatusCodeSame(404, 'Paid once.');

        // February takes up a credit January never carried: the portal rejects it, unexplained at « Avertissements ».
        $this->prepare($client, $dossier, '2026-02-01', ['base_A1' => '500', 'base_08' => '500', 'tax_08' => '100', 'tax_22' => '50']);
        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-02-01'));
        $client->request('POST', $this->url($dossier, '/tax/portal/vat/2026-02-01'), ['_token' => (string) $crawler->filter('form.px-confirmbar input[name="_token"]')->attr('value')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'CA3-E04 Ligne 22 : le crédit reporté de 50 € n’est pas celui de la déclaration précédente déposée, ligne 27.');
        self::assertSelectorTextNotContains('main', 'en reporte', 'The credit expected is the calculation’s: not at this level.');
        self::assertSelectorTextNotContains('main', 'se reprend, à l’euro près', 'Explained at level G only.');

        // March is not over on 15/03.
        $this->prepare($client, $dossier, '2026-03-01', []);
        $crawler = $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-03-01'));
        $client->request('POST', $this->url($dossier, '/tax/portal/vat/2026-03-01'), ['_token' => (string) $crawler->filter('form.px-confirmbar input[name="_token"]')->attr('value')]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'CA3-E01 Période non échue');

        $client->request('GET', $this->url($dossier, '/tax/calendar'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '19/02/2026 Déclaration et paiement de la TVA (CA3) Janvier 2026 Faite');
        self::assertSelectorTextContains('main', '19/03/2026 Déclaration et paiement de la TVA (CA3) Février 2026 Échéance proche');
        self::assertSelectorTextContains('main', '20/04/2026 Déclaration et paiement de la TVA (CA3) Mars 2026 À venir');
        $client->request('GET', $this->url($dossier, '/tax/portal'));
        self::assertSelectorTextContains('main', 'TVA février 2026 : échéance proche, échéance le 19/03/2026.');
        self::assertSelectorTextContains('main', 'CA3-2026-000001');

        $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-01-01/comparison'));
        self::assertResponseStatusCodeSame(404, 'The comparison reads the calculation: never the student’s.');

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $client->request('GET', '/teacher/classes/'.$class->getId().'/tax-filings');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Morel Inès');
        self::assertSelectorTextContains('main', 'CA3-2026-000001');
        $client->request('GET', $this->url($dossier, '/tax/portal/vat/2026-01-01/comparison'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Calcul depuis les écritures');
        self::assertSelectorTextContains('main', 'Ventes, prestations de services');
    }

    /** @param array<string, string> $fields */
    private function prepare(KernelBrowser $client, Dossier $dossier, string $start, array $fields): void
    {
        $crawler = $client->request('GET', $this->url($dossier, '/tax/vat/'.$start.'/ca3'));
        $client->request('POST', $this->url($dossier, '/tax/vat/'.$start.'/ca3'), ['_token' => (string) $crawler->filter('#vat-ca3 input[name="_token"]')->attr('value'), 'action' => 'prepare'] + $fields);
        self::assertResponseRedirects($this->url($dossier, '/tax/vat/'.$start.'/ca3'), null, $start);
    }

    /** @return array{KernelBrowser, Dossier, SchoolClass} the client signed in as ines.morel, her dossier, her class */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($cg1, $martin, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));

        return [$client, $dossier, $cg1];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
