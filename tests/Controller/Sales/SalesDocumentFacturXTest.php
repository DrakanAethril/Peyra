<?php

declare(strict_types=1);

namespace App\Tests\Controller\Sales;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Service\EInvoicing\FacturXReader;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Télécharger la Factur-X » (step 6.3c): offered on a validated invoice only, it gives the page of
 * the PDF as a PDF/A-3 carrying the CII XML of the invoice, which reads back and is valid.
 */
final class SalesDocumentFacturXTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testAValidatedInvoiceIsDownloadedAsAFacturX(): void
    {
        [$client, $dossier] = $this->school();

        $crawler = $client->request('GET', $this->url($dossier, '/sales/invoice/new'));
        $form = $crawler->filter('#sales-form')->form();
        $values = $form->getPhpValues();
        $values['customer'] = 'C0019';
        $values['lines'] = [['article' => '', 'designation' => 'Pose', 'unit' => 'heure', 'quantity' => '10', 'unitPrice' => '100,00', 'discount' => '', 'rate' => '20']];
        $client->request('POST', $form->getUri(), $values);
        $crawler = $client->followRedirect();
        $draft = $client->getRequest()->getPathInfo();
        self::assertSelectorNotExists('a:contains("Télécharger la Factur-X")');
        $client->request('GET', $draft.'/facturx');
        self::assertResponseStatusCodeSame(404, 'A draft is not a Factur-X.');

        $crawler = $client->request('GET', $draft);
        $client->submit($crawler->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Facture FV-2026-0001');
        $link = $client->getCrawler()->selectLink('Télécharger la Factur-X')->link();
        $client->click($link);

        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('FV-2026-0001.pdf', (string) $client->getResponse()->headers->get('Content-Disposition'));
        $xml = new FacturXReader()->extract((string) $client->getInternalResponse()->getContent());
        self::assertSame([], new CiiSchema(\dirname(__DIR__, 3).'/config/einvoicing/xsd/Factur-X_1.09.2_EN16931.xsd')->errors($xml));
        self::assertSame('FV-2026-0001', CiiInvoiceReader::read($xml)->number);
    }

    /** @return array{KernelBrowser, Dossier} */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel');
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        \assert($ines instanceof User && $year instanceof SchoolYear);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $client->getContainer()->get(DossierContext::class)->leave();

        return [$client, $dossier];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
