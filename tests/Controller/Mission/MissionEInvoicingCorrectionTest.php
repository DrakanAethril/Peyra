<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Document\DocumentType;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Document\Documents;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\Document\VatLine;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The electronic invoicing of a mission corrected by comparison (step 6.3j2). The template carries the Scierie's
 * Factur-X FA-2611-0457, which the platform makes available to each copy, and Hartmann's acquisition from Germany,
 * which the 2nd decade of March reports (1 560,00 HT, VAT autoliquidated at 20 %: 312,00). prof.durand's answer key refuses the invoice for TX_TVA_ERR and files the
 * decade: the answer key records both. Lucas does the same, Manon refuses for DEST_ERR and forgets the decade. The
 * correction says it - by error, on her copy, with the level proposed for the activities of P1 and P3 -; Lucas's
 * copy is conforming; a student reaches none of it.
 */
final class MissionEInvoicingCorrectionTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    private const string FIXTURE = '/Fixtures/EInvoicing/FA-2611-0457.xml';

    public function testTheAnswerKeyRecordsThePlatformAndTheCorrectionComparesIt(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $students = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $this->submitLogin($client, $login);
            $students[] = (int) $this->account($client, $login)?->getId();
            $this->signOut($client);
        }
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($durand, $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $template = $this->ledgerDossier();
        $this->platformReady($client, $template);
        $container->get(DossierContext::class)->reset();

        $base = '/teacher/library/'.$template->getId().'/distribute';
        $crawler = $client->request('GET', $base.'/summary?'.http_build_query(['class' => $cg1->getId(), 'step' => 1, 'pick' => $students, 'mode' => 'individual']));
        $token = (string) $crawler->filter('form[action="'.$base.'"] input[name="_token"]')->attr('value');
        $launch = (string) $crawler->filter('form[action="'.$base.'"] input[name="launch"]')->attr('value');
        $client->request('POST', $base, ['_token' => $token, 'launch' => $launch, 'class' => $cg1->getId(), 'pick' => $students, 'mode' => 'individual']);
        self::assertResponseStatusCodeSame(303);

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('Saved.');
        $distribution = $container->get(DistributionRepository::class)->findOneBy([], ['id' => 'DESC']) ?? throw new \LogicException('Distributed.');
        $dossiers = [];
        foreach ($container->get(DistributionCopyRepository::class)->findByDistribution($distribution) as $copy) {
            $dossiers[$copy->getStudent()?->getLogin() ?? ''] = $copy->getDossier() ?? throw new \LogicException('Copied: '.$copy->getState()->value.' '.$copy->getFailure());
        }
        $now = new \DateTimeImmutable();
        $mission = $container->get(MissionSheet::class)->create($template, 'Factures électroniques de mars', $durand, $now);
        $mission->aimAt(['A1.5', 'A3.2', 'A2.1']);
        $answerKeys = $container->get(AnswerKeys::class);
        $key = $answerKeys->play($mission, $durand, $now);
        $this->play($client, $key, $durand, 'TX_TVA_ERR', true);
        $answerKeys->record($mission, $durand, $now);

        $recorded = $container->get(MissionAnswerKeyRepository::class)->findOneByMission($mission)?->getEInvoicing();
        self::assertNotNull($recorded);
        self::assertSame([], $recorded['issued']);
        self::assertSame([['number' => 'FA-2611-0457', 'seller' => '512904337', 'supplier' => 'Scierie du Haut-Forez', 'answer' => 210, 'reason' => 'TX_TVA_ERR']], $recorded['received']);
        self::assertCount(1, $recorded['filings']);
        self::assertSame(['transactions', '2026-03-11', '2026-03-20'], [$recorded['filings'][0]['kind'], $recorded['filings'][0]['start'], $recorded['filings'][0]['end']]);
        self::assertSame([['direction' => 'purchase', 'number' => 'HAR-2026-0041', 'date' => '2026-03-12', 'category' => 'LB', 'base' => 156_000, 'vat' => 31_200]], $recorded['filings'][0]['international']);

        $given = (int) $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now)->getId();
        $this->play($client, $dossiers['lucas.bernard'], $durand, 'TX_TVA_ERR', true);
        $this->play($client, $dossiers['manon.chevalier'], $durand, 'DEST_ERR', false);
        $container->get(DossierContext::class)->reset();
        $correction = '/teacher/missions/'.$given.'/correction';

        $client->request('GET', $correction.'?view=errors');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'FA-2611-0457 · Scierie du Haut-Forez : refusée, motif DEST_ERR au lieu de motif TX_TVA_ERR');
        self::assertSelectorTextContains('table', 'Transactions du 11/03/2026 au 20/03/2026 : e-reporting non déposé (échéance le 30/03/2026)');

        $crawler = $client->request('GET', $correction.'/'.$dossiers['lucas.bernard']->getId());
        self::assertResponseIsSuccessful();
        $section = $crawler->filter('section[aria-label="Facture électronique"]');
        self::assertStringContainsString('1 sur 1 réponse d’acheteur conforme · 1 sur 1 période d’e-reporting conforme', $section->text());
        self::assertStringContainsString('Conforme au corrigé', $section->text());
        self::assertSame('4', $crawler->filter('input[name="levels[A1.5]"][checked]')->attr('value'), 'P1: the answer and the period conforming, the refusal the answer key made too: Maîtrisé');
        self::assertCount(0, $crawler->filter('input[name="levels[A2.1]"][checked]'), 'P2 is not the platform: nothing to judge, nothing proposed');

        $crawler = $client->request('GET', $correction.'/'.$dossiers['manon.chevalier']->getId());
        self::assertResponseIsSuccessful();
        $section = $crawler->filter('section[aria-label="Facture électronique"]');
        self::assertStringContainsString('Autre motif', $section->text());
        self::assertStringContainsString('Non déposée', $section->text());
        self::assertSame('1', $crawler->filter('input[name="levels[A3.2]"][checked]')->attr('value'), 'P3: nothing conforming, non acquis');
        // The other reason and the period not filed; the pièce discarded like the answer key did is not a third (review 6.3l).
        self::assertSelectorTextContains('main', '2 écarts');

        // The correction is never a student's.
        $this->signOut($client);
        $this->submitLogin($client, 'manon.chevalier');
        $client->request('GET', $correction.'/'.$dossiers['manon.chevalier']->getId());
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $correction.'?view=errors');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The template's platform: the dossier in the e-reporting from 01/03/2026, the Scierie identified and its
     * Factur-X arrived on 12/03, Hartmann (Germany) and its acquisition of 12/03 posted from its pièce.
     */
    private function platformReady(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $entityManager, $dossier): void {
            $settings = new EInvoicingSettings($dossier);
            $settings->describe(CompanySize::Small, new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-01'), 'Plateforme agréée simulée', '0238');
            $entityManager->persist($settings);
            $scierie = $container->get(ThirdPartyRepository::class)->findOneByCode($dossier, 'F0001') ?? throw new \LogicException('F0001');
            $scierie->identify('512904337', 'FR41512904337');
            $entityManager->flush();

            $key = $container->get(DossierFiles::class)->storeContents((int) $dossier->getId(), Documents::CATEGORY, 'pdf', '%PDF-1.7 test');
            $document = new Document($dossier, DocumentType::PurchaseInvoice, $key, 'FA-2611-0457.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-12'), null);
            $document->carryEInvoice((string) file_get_contents(\dirname(__DIR__, 2).self::FIXTURE));
            $container->get(Documents::class)->readEInvoice($document);
            $document->generatedFrom(['format' => 'facturx']);
            $entityManager->persist($document);
            $entityManager->flush();
            $container->get(PieceProcessing::class)->arrived($document, 'test');

            $hartmann = new ThirdParty($dossier, 'F0006', ThirdPartyKind::Supplier, 'Hartmann Beschläge');
            $hartmann->keepOn($container->get(AccountRepository::class)->findOneByNumber($dossier, '401000'), '401HART');
            $hartmann->identify(null, 'DE999999999');
            $hartmann->locate('Fiktivstraße 4', null, '70173', 'Stuttgart', 'DE', null, null, null);
            $entityManager->persist($hartmann);
            $entityManager->flush();
            $entry = $this->entry($dossier, 'ACH', '2026-03-12', 'HAR-2026-0041', ['601000 D 1560.00', '445660 D 312.00', '445200 C 312.00', '401000/F0006 C 1560.00'], true, 'Hartmann Beschläge HAR-2026-0041');
            $harKey = $container->get(DossierFiles::class)->storeContents((int) $dossier->getId(), Documents::CATEGORY, 'pdf', '%PDF-1.7 test');
            $piece = new Document($dossier, DocumentType::PurchaseInvoice, $harKey, 'HAR-2026-0041.pdf', 'application/pdf', new \DateTimeImmutable('2026-03-14'), null);
            $piece->read(DocumentType::PurchaseInvoice, $hartmann, 'HAR-2026-0041', new \DateTimeImmutable('2026-03-12'), null, null, [new VatLine('0', Money::cents(156_000), Money::zero())], Money::cents(156_000), Money::zero(), Money::cents(156_000));
            $piece->posted($entry);
            $entityManager->persist($piece);
            $entityManager->flush();
        });
    }

    /** A copy played: the date moved to 25/03, the Scierie's invoice refused for that motive, the 2nd decade filed or not. */
    private function play(KernelBrowser $client, Dossier $dossier, User $by, string $motive, bool $file): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $context->within($dossier, function () use ($container, $entityManager, $dossier, $by, $motive, $file): void {
            $container->get(DossierDates::class)->move($dossier, new \DateTimeImmutable('2026-03-25'), $by, new \DateTimeImmutable());
            $entityManager->flush();
            $received = $container->get(EInvoiceRepository::class)->findReceivedOf($dossier);
            self::assertCount(1, $received, 'the Scierie’s Factur-X made available');
            self::assertNull($container->get(EInvoicePlatform::class)->answer($received[0], LifecycleStatus::Refused, $motive, null, $by));
            if ($file) {
                $filings = $container->get(EReportingFilings::class);
                $outcome = $filings->file($dossier, $filings->period($dossier, '2026-03-11') ?? throw new \LogicException('The 2nd decade.'), $by);
                self::assertNotNull($outcome->filing, implode(' ', array_map(static fn ($fault): string => $fault->code, $outcome->faults)).($outcome->refusal ?? ''));
                self::assertTrue($outcome->filing->isDeposited());
            }
            $entityManager->flush();
        });
    }
}
