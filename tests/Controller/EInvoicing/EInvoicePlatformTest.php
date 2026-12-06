<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\CompanySize;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\FacturXReader;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Déposer sur la plateforme » and Plateforme agréée › Facture émise (step 6.3d): a deposit accepted
 * is 200 then 201, 202, 203 the same day, read back on the platform's page with what the
 * administration received and the Factur-X kept; an invoice goes once. At level G a rejection keeps
 * nothing and says its motives explained; at level A it is kept as 213 Rejetée. A customer who is
 * an individual, or a dossier that does not issue yet, deposits nothing at any level.
 */
final class EInvoicePlatformTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    public function testAnAcceptedDepositIsReadOnThePlatform(): void
    {
        [$client, $dossier] = $this->school();
        $fiche = $this->validatedInvoice($client, $dossier);
        self::assertSelectorTextContains('body', 'Pas encore déposée sur la plateforme');

        $token = $this->deposit($client, $fiche);

        self::assertSelectorTextContains('body', 'Facture FV-2026-0001 déposée sur la plateforme : flux FX-2026-000001.');
        self::assertSelectorNotExists('button:contains("Déposer sur la plateforme")');
        self::assertSelectorTextContains('body', 'Déposée le 15/03/2026');
        $client->click($client->getCrawler()->selectLink('FX-2026-000001')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Plateforme agréée · Facture FV-2026-0001');
        $statuses = $client->getCrawler()->filter('table')->first()->filter('tbody tr');
        self::assertCount(4, $statuses);
        self::assertStringContainsString('203', $statuses->eq(0)->text());
        self::assertStringContainsString('200', $statuses->eq(3)->text());
        self::assertStringContainsString('Déposée', $statuses->eq(3)->text());
        self::assertStringContainsString('Plateforme', $statuses->eq(3)->text());
        self::assertSelectorTextContains('body', 'atteste que la facture est contrôlée et conforme'); // level G: the definition
        self::assertSelectorTextContains('body', 'Ce que l’administration a reçu');
        self::assertSelectorTextContains('body', '512904331');
        self::assertSelectorTextContains('body', 'Statuts transmis à l’administration : 200 Déposée le 15/03/2026.');
        self::assertSelectorExists('details pre');

        $client->click($client->getCrawler()->selectLink('Télécharger la Factur-X')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $client->getResponse()->headers->get('Content-Type'));
        self::assertSame('FV-2026-0001', CiiInvoiceReader::read(new FacturXReader()->extract((string) $client->getInternalResponse()->getContent()))->number);

        $client->request('POST', $fiche.'/deposit', ['_token' => $token]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'La facture FV-2026-0001 est déjà sur la plateforme (flux FX-2026-000001) : une facture ne se dépose qu’une fois.');
        self::assertSame(1, $this->rows($client, $dossier, EInvoice::class));
        self::assertSame(4, $this->rows($client, $dossier, EInvoiceStatus::class));

        $client->request('GET', '/d/'.$dossier->getId().'/documents/platform/issued/FV-2026-0099');
        self::assertResponseStatusCodeSame(404);
    }

    public function testARejectionKeepsNothingAtGAndIsKeptAtA(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->customer($client, $dossier, null);
        $this->level($client, $ines, AssistanceLevel::Warnings); // G refuses to validate an invoice missing the customer's SIREN
        $fiche = $this->validatedInvoice($client, $dossier);
        $this->level($client, $ines, AssistanceLevel::Guided);
        $client->request('GET', $fiche);

        $this->deposit($client, $fiche);
        self::assertSelectorTextContains('.px-alert', 'La plateforme refuserait la facture');
        self::assertSelectorTextContains('.px-portal__faults', 'SIRET_ERR');
        self::assertSelectorTextContains('.px-portal__faults small', 'Le SIREN du client, neuf chiffres, est obligatoire');
        self::assertSame(0, $this->rows($client, $dossier, EInvoice::class));

        $this->level($client, $ines, AssistanceLevel::Warnings);
        $client->request('GET', $fiche);
        $this->deposit($client, $fiche);
        self::assertSelectorTextContains('body', 'Facture FV-2026-0001 rejetée par la plateforme : elle est à annuler par un avoir.');
        self::assertSelectorTextContains('body', 'Rejetée le 15/03/2026 : SIRET erroné ou absent');
        self::assertSame(1, $this->rows($client, $dossier, EInvoice::class));
        $client->click($client->getCrawler()->selectLink('FX-2026-000001')->link());
        self::assertSelectorTextContains('.px-alert', 'Facture rejetée');
        $statuses = $client->getCrawler()->filter('table')->first()->filter('tbody tr');
        self::assertCount(1, $statuses);
        self::assertStringContainsString('SIRET_ERR', $statuses->text());
        self::assertSelectorTextNotContains('body', 'a détecté une anomalie sur la facture'); // level A: no definition
    }

    public function testAnIndividualOrADossierNotIssuingYetDepositsNothing(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->level($client, $ines, AssistanceLevel::None);
        $this->customer($client, $dossier, '512904331', individual: true);
        $fiche = $this->validatedInvoice($client, $dossier);

        $this->deposit($client, $fiche);
        self::assertSelectorTextContains('.px-alert', 'Ce n’est pas une facture électronique : elle relève de l’e-reporting (client particulier).');

        $this->customer($client, $dossier, '512904331');
        $this->settings($client, $dossier, '2026-09-01');
        $client->request('GET', $fiche);
        $this->deposit($client, $fiche);
        self::assertSelectorTextContains('.px-alert', 'Le dossier n’émet pas encore de factures électroniques : il y entre le 01/09/2026');
        self::assertSame(0, $this->rows($client, $dossier, EInvoice::class));
    }

    /** @return array{KernelBrowser, Dossier, User} */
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
        $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $this->installPlan($dossier);
        $this->prepareLedger($dossier);
        $client->getContainer()->get(DossierContext::class)->leave();
        $this->customer($client, $dossier, '512904331');
        $this->settings($client, $dossier, '2026-03-01');
        $this->level($client, $ines, AssistanceLevel::Guided);

        return [$client, $dossier, $ines];
    }

    /** C0019 as a professional established in France, with that SIREN. */
    private function customer(KernelBrowser $client, Dossier $dossier, ?string $siren, bool $individual = false): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $customer = $container->get(ThirdPartyRepository::class)->findOneByCode($dossier, 'C0019') ?? throw new \LogicException('C0019.');
        $customer->describe('C0019', $customer->getKind(), $individual ? 'Girard, Jean et Anne' : 'Charpentes Girard SAS', $individual);
        $customer->identify($siren, null === $siren || $individual ? null : 'FR'.str_pad((string) ((12 + 3 * ((int) $siren % 97)) % 97), 2, '0', \STR_PAD_LEFT).$siren);
        $customer->locate('12 rue des Tilleuls', null, '42000', 'Saint-Étienne', 'FR', null, null, null);
        $container->get(EntityManagerInterface::class)->flush();
        $container->get(DossierContext::class)->leave();
    }

    private function settings(KernelBrowser $client, Dossier $dossier, string $issuingFrom): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->enter($dossier);
        $settings = $entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, new \DateTimeImmutable($issuingFrom), null, 'Plateforme agréée simulée', '0238');
        $entityManager->persist($settings);
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }

    /** A validated invoice of 1 000,00 HT to C0019; the fiche's address. */
    private function validatedInvoice(KernelBrowser $client, Dossier $dossier): string
    {
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/sales/invoice/new');
        $form = $crawler->filter('#sales-form')->form();
        $values = $form->getPhpValues();
        $values['customer'] = 'C0019';
        $values['operationCategory'] = 'services';
        $values['lines'] = [['article' => '', 'designation' => 'Pose', 'unit' => 'heure', 'quantity' => '10', 'unitPrice' => '100,00', 'discount' => '', 'rate' => '20']];
        $client->request('POST', $form->getUri(), $values);
        $client->followRedirect();
        $fiche = $client->getRequest()->getPathInfo();
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Facture FV-2026-0001');

        return $fiche;
    }

    /** « Déposer sur la plateforme », confirmed; the token it was sent with. */
    private function deposit(KernelBrowser $client, string $fiche): string
    {
        $form = $client->getCrawler()->filter('form.px-confirmbar[action$="/deposit"]')->form();
        $client->submit($form);
        self::assertResponseRedirects($fiche);
        $client->followRedirect();

        return (string) $form->get('_token')->getValue();
    }

    private function level(KernelBrowser $client, User $user, AssistanceLevel $level): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(User::class, $user->getId()) ?? throw new \LogicException('The student.'))->setAssistanceLevel($level);
        $entityManager->flush();
    }

    /** @param class-string $class */
    private function rows(KernelBrowser $client, Dossier $dossier, string $class): int
    {
        $context = $client->getContainer()->get(DossierContext::class);
        $context->enter($dossier);
        $count = (int) $client->getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()->select('COUNT(e.id)')->from($class, 'e')->getQuery()->getSingleScalarResult();
        $context->leave();

        return $count;
    }
}
