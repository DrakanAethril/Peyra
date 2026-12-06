<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\EInvoicing\EReportingPreparation;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Document\DocumentType;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Service\Document\VatLine;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pièces › Factures électroniques › E-reporting (step 6.3h): the calendar of the decades, a period's preparation
 * - a private customer's invoice in TPS1, Hartmann's acquisition in LB, its category chosen in the draft (F10) -,
 * the deposit: before the period's end, G stops it and keeps nothing, A keeps a 301; after it, a 300 numbered
 * ER-2026-…, late past the deadline; a second deposit of the period is REJ_UNI under the dossier's lock.
 */
final class EReportingTest extends WebTestCase
{
    use EInvoicingScenario;

    public function testACalendarAPreparationAndItsDeposits(): void
    {
        [$client, $dossier, $ines] = $this->school();
        $this->customer($client, $dossier, null, individual: true);
        $this->enterEReporting($client, $dossier);
        $this->validatedInvoice($client, $dossier);
        $this->hartmann($client, $dossier);
        $base = '/d/'.$dossier->getId().'/documents/einvoices/ereporting';

        $client->request('GET', $base);
        self::assertResponseIsSuccessful();
        $rows = $client->getCrawler()->filter('table tbody tr');
        self::assertCount(2, $rows, $client->getCrawler()->filter('main')->text());
        self::assertStringContainsString('2e décade de mars 2026', $rows->eq(0)->text());
        self::assertStringContainsString('30/03/2026', $rows->eq(0)->text());
        self::assertStringContainsString('En cours', $rows->eq(0)->text());
        self::assertStringContainsString('1re décade de mars 2026', $rows->eq(1)->text());
        self::assertSelectorExists('a[aria-current="page"]:contains("E-reporting"), a.is-current:contains("E-reporting")');

        $client->click($client->getCrawler()->selectLink('2e décade de mars 2026')->link());
        self::assertResponseIsSuccessful();
        $tables = $client->getCrawler()->filter('table');
        self::assertStringContainsString('TPS1', self::flat($tables->eq(0)->text()));
        self::assertStringContainsString('1 000,00', self::flat($tables->eq(0)->text()));
        self::assertStringContainsString('200,00', self::flat($tables->eq(0)->text()));
        self::assertSelectorExists('a[href$="/sales/documents/'.$this->saleId($client, $dossier).'"]');
        self::assertStringContainsString('HAR-2026-0041', self::flat($tables->eq(1)->text()));
        self::assertStringContainsString('DE999999999', self::flat($tables->eq(1)->text()));
        self::assertSelectorTextContains('body', 'client particulier'); // level G: why the line is there
        self::assertSelectorTextContains('.px-portal__faults', 'REJ_PER');

        // F10: Hartmann's category, LB proposed, changed to LBPS.
        $form = $client->getCrawler()->filter('#ereporting-draft')->form();
        self::assertSame('LB', $form->get('category[F0006|HAR-2026-0041]')->getValue());
        $form['category[F0006|HAR-2026-0041]'] = 'LBPS';
        $client->submit($form);
        self::assertResponseRedirects($base.'/2026-03-11');
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Préparation de la 2e décade de mars 2026 enregistrée.');
        self::assertSame('LBPS', $client->getCrawler()->filter('#ereporting-draft')->form()->get('category[F0006|HAR-2026-0041]')->getValue());

        // Before the end of the period: G stops, nothing kept.
        $client->click($client->getCrawler()->selectLink('Déposer sur la plateforme')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.px-portal', 'Simulation');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.px-portal__faults', 'REJ_PER');
        self::assertSelectorTextContains('.px-portal__faults small', 'une fois la période terminée');
        self::assertSame(0, $this->rows($client, $dossier, EReportingFiling::class));

        // At A it leaves and comes back 301.
        $this->level($client, $ines, AssistanceLevel::Warnings);
        $client->request('GET', $base.'/2026-03-11/filing');
        $client->submit($client->getCrawler()->filter('form.px-confirmbar')->form());
        self::assertResponseRedirects($base.'/filings/ER-2026-000001');
        $client->followRedirect();
        self::assertSelectorTextContains('.px-alert', '301 Rejetée');
        self::assertSelectorTextContains('.px-portal__faults', 'REJ_PER');

        // After the deadline (30/03), at G: 300, late.
        $this->level($client, $ines, AssistanceLevel::Guided);
        $this->moveTo($client, $dossier, $ines, '2026-04-01');
        $client->request('GET', $base.'/2026-03-11/filing');
        $form = $client->getCrawler()->filter('form.px-confirmbar')->form();
        $client->submit($form);
        self::assertResponseRedirects($base.'/filings/ER-2026-000002');
        $client->followRedirect();
        self::assertSelectorTextContains('.px-alert', '300 Déposée');
        self::assertSelectorTextContains('.px-alert', 'hors délai');
        self::assertStringContainsString('LBPS', $client->getCrawler()->filter('table')->eq(1)->text());

        $client->request('GET', $base);
        self::assertStringContainsString('Déposée', $client->getCrawler()->filter('table tbody tr')->eq(2)->text());
        self::assertStringContainsString('ER-2026-000002', $client->getCrawler()->filter('table tbody tr')->eq(2)->text());

        // A second deposit of the period: REJ_UNI - stopped at G, kept as a 301 at A; never a second 300.
        $client->request('POST', $base.'/2026-03-11/filing', ['_token' => $form->get('_token')->getValue()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.px-portal__faults', 'REJ_UNI');
        $this->level($client, $ines, AssistanceLevel::None);
        $client->request('POST', $base.'/2026-03-11/filing', ['_token' => $form->get('_token')->getValue()]);
        self::assertResponseRedirects($base.'/filings/ER-2026-000003');
        self::assertSame(3, $this->rows($client, $dossier, EReportingFiling::class));
        self::assertSame(1, $this->rows($client, $dossier, EReportingPreparation::class));

        // The first decade has nothing to transmit: nothing to deposit.
        $client->request('GET', $base.'/2026-03-01');
        self::assertSelectorTextContains('body', 'Rien à transmettre');
        self::assertSelectorNotExists('a:contains("Déposer sur la plateforme")');

        // Not a period of the calendar.
        $client->request('GET', $base.'/2026-03-12');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $base.'/2026-02-21');
        self::assertResponseStatusCodeSame(404);
    }

    /** Spaces as typed: the amounts' thin spaces read as plain ones. */
    private static function flat(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }

    private function enterEReporting(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->enter($dossier);
        $settings = $entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-01'), 'Plateforme agréée simulée', '0238');
        $entityManager->persist($settings);
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }

    /** Hartmann Beschläge (Germany) and its acquisition of 12/03, posted from its pièce: 1 560,00 HT, VAT autoliquidated 312,00. */
    private function hartmann(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->enter($dossier);
        $dossier = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $hartmann = new ThirdParty($dossier, 'F0006', ThirdPartyKind::Supplier, 'Hartmann Beschläge');
        $hartmann->keepOn($container->get(AccountRepository::class)->findOneByNumber($dossier, '401000'), '401HART');
        $hartmann->identify(null, 'DE999999999');
        $hartmann->locate('Fiktivstraße 4', null, '70173', 'Stuttgart', 'DE', null, null, null);
        $entityManager->persist($hartmann);
        $entityManager->flush();
        $entry = $this->entry($dossier, 'ACH', '2026-03-12', 'HAR-2026-0041', ['601000 D 1560.00', '445660 D 312.00', '445200 C 312.00', '401000/F0006 C 1560.00'], true, 'Hartmann Beschläge HAR-2026-0041');
        $piece = new Document($dossier, DocumentType::PurchaseInvoice, 'dossiers/'.$dossier->getId().'/pieces/har.pdf', 'HAR-2026-0041.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-14'), null);
        $piece->read(DocumentType::PurchaseInvoice, $hartmann, 'HAR-2026-0041', new \DateTimeImmutable('2026-03-12'), null, null, [new VatLine('0', Money::cents(156_000), Money::zero())], Money::cents(156_000), Money::zero(), Money::cents(156_000));
        $piece->posted($entry);
        $entityManager->persist($piece);
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }

    private function saleId(KernelBrowser $client, Dossier $dossier): int
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $id = (int) $container->get(EntityManagerInterface::class)->createQuery('SELECT d.id FROM App\Entity\Sales\SalesDocument d WHERE d.number = :number')->setParameter('number', 'FV-2026-0001')->getSingleScalarResult();
        $container->get(DossierContext::class)->leave();

        return $id;
    }

    private function moveTo(KernelBrowser $client, Dossier $dossier, User $by, string $day): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->enter($dossier);
        $entityManager = $container->get(EntityManagerInterface::class);
        $saved = $entityManager->find(Dossier::class, $dossier->getId()) ?? throw new \LogicException('The dossier.');
        $user = $entityManager->find(User::class, $by->getId()) ?? throw new \LogicException('The student.');
        $container->get(DossierDates::class)->move($saved, new \DateTimeImmutable($day), $user, new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager->flush();
        $container->get(DossierContext::class)->leave();
    }
}
