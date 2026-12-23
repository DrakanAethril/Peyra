<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\FecImportJob;
use App\Entity\Accounting\Journal;
use App\Entity\Document\Document;
use App\Entity\Dossier\Distribution;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Entity\Payroll\PayrollEstablishment;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\JournalType;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Document\DocumentType;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntrySubscriptionRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\PayrollBodyRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Subscription\SubscriptionDraft;
use App\Service\Accounting\Subscription\SubscriptionSheet;
use App\Service\Accounting\Template\TemplateDraft;
use App\Service\Accounting\Template\TemplateLineDraft;
use App\Service\Accounting\Template\TemplateSheet;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Analytics\Budgets\Budgets;
use App\Service\Analytics\Costs\CostStudies;
use App\Service\Assets\FixedAssetDraft;
use App\Service\Assets\FixedAssetSheet;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Rule\BankRules;
use App\Service\Banking\Statement\BankStatements;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Document\Documents;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Finance\Investment\InvestmentStudies;
use App\Service\Identity\SchoolClasses;
use App\Service\Inventory\ArticleDraft;
use App\Service\Inventory\ArticleSheet;
use App\Service\Inventory\Stock\StockCounts;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\Money;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\RegulatoryFixtures;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use App\Tests\Support\SocialFilingFixtures;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Each main screen as each kind of account (README of the plan, § 6): the cheapest place to notice
 * that a screen gained or lost a role by accident. A refusal to a signed-in person is a 404; the
 * refused account (enzo.petit, outside the BTS CG) never gets a session, so it is sent to the
 * sign-in page like anybody else. Extend the table with every new screen.
 */
final class RoleAccessSmokeTest extends WebTestCase
{
    use SavesDossiers;
    use BuildsSchool;
    use SignsIn;
    use SocialFilingFixtures;

    /** login per role; `refused` is an account the entry rule turns away */
    private const array ACCOUNTS = [
        'student' => 'ines.morel',
        'teacher' => 'prof.durand',
        'admin' => 'prof.martin',
        'refused' => 'enzo.petit',
    ];

    /** @return iterable<string, array{string, array<string, int>}> url => expected status per role */
    public static function screens(): iterable
    {
        $public = ['student' => 200, 'teacher' => 200, 'admin' => 200, 'refused' => 200];
        yield 'À propos' => ['/about', $public];
        yield 'Journal des versions' => ['/changelog', $public];
        yield 'Santé' => ['/health', $public];
        yield 'Accueil' => ['/', ['student' => 302, 'teacher' => 302, 'admin' => 302, 'refused' => 302]];
        yield 'Mes dossiers' => ['/dossiers', ['student' => 200, 'teacher' => 404, 'admin' => 404, 'refused' => 302]];
        yield 'Accueil enseignant' => ['/teacher', ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302]];
        yield 'Enseignants de la filière' => ['/teacher/admin/teachers', ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302]];
        yield 'Administrateurs' => ['/teacher/admin/administrators', ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302]];
        yield 'Candidats administrateurs' => ['/teacher/admin/administrators/candidates?q=pr', ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302]];
        yield 'Journal des connexions' => ['/teacher/admin/logins', ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302]];
        yield 'Journal d’administration' => ['/teacher/admin/journal', ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302]];
        $teachers = ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302];
        $admins = ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302];
        yield 'Classes de l’année' => ['/teacher/classes', $teachers];
        yield 'Aide' => ['/teacher/help', $teachers];
        yield 'Aide-mémoire (étudiant)' => ['/dossiers/aide-memoire', ['student' => 200, 'teacher' => 404, 'admin' => 404, 'refused' => 302]];
        yield 'Aide-mémoire (enseignant)' => ['/teacher/aide-memoire', $teachers];
        yield 'Recherche dans l’aide' => ['/teacher/help-search?q=classe', $teachers];
        yield 'Article d’aide' => ['/teacher/help/se-connecter', $teachers];
        yield 'Article d’aide inconnu' => ['/teacher/help/inconnu', ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302]];
        yield 'À placer' => ['/teacher/classes/unplaced', $teachers];
        yield 'Sortis de la filière' => ['/teacher/classes/unplaced?show=departed', $teachers];
        yield 'Passage de classe' => ['/teacher/classes/promotion', $teachers];
        yield 'Années précédentes' => ['/teacher/classes/past', $teachers];
        yield 'Recherche d’étudiants' => ['/teacher/students/search?q=mo', $teachers];
        yield 'Années scolaires' => ['/teacher/admin/years', $admins];
        yield 'Classes (administration)' => ['/teacher/admin/classes', $admins];
        yield 'Correspondance avec l’annuaire' => ['/teacher/admin/directory', $admins];
        yield 'Recherche d’enseignants' => ['/teacher/admin/classes/teachers/search?q=pr', $admins];
        yield 'Paramètres réglementaires' => ['/teacher/regulatory', $teachers];
        yield 'Bibliothèque › Dossiers modèles' => ['/teacher/library', $teachers];
        yield 'Bibliothèque › Dossiers modèles, filtrés' => ['/teacher/library?shelf=mine&q=vasseur', $teachers];
        yield 'Bibliothèque › Partages' => ['/teacher/library/shares', $teachers];
        yield 'Bibliothèque › Distribution' => ['/teacher/library/distributions', $teachers];
        yield 'Bibliothèque › Missions' => ['/teacher/library/missions', $teachers];
        yield 'Nouvelle mission' => ['/teacher/library/missions/new', $teachers];
        yield 'Nouveau dossier modèle' => ['/teacher/library/new', $teachers];
        yield 'Nouveau dossier modèle vide' => ['/teacher/library/new/empty', $teachers];
        yield 'Nouveau dossier modèle depuis un FEC' => ['/teacher/library/new/fec', $teachers];
        // « Avec Claude » (step 10.14) creates nothing: it says how to add the connector, or that it is closed.
        yield 'Nouveau dossier modèle avec Claude' => ['/teacher/library/new/claude', $teachers];
        yield 'Pièces › Générateur' => ['/teacher/documents/generator', $teachers];
        yield 'Pièces › Générateur › Relevés' => ['/teacher/documents/statements', $teachers];
        // The Claude connector (step 10.11): delivered « administrateurs seulement », so « Connexions à
        // Claude » does not exist for a teacher who is no administrator; discovery and the consent
        // screen are public (an unknown client is shown a 400, never sent anywhere).
        yield 'Connexions à Claude' => ['/teacher/connector', $admins];
        yield 'Connecteur Claude (administration)' => ['/teacher/admin/connector', $admins];
        yield 'Découverte OAuth (serveur)' => ['/.well-known/oauth-authorization-server', $public];
        yield 'Découverte OAuth (ressource)' => ['/.well-known/oauth-protected-resource/mcp', $public];
        yield 'Consentement, client inconnu' => ['/oauth/authorize?client_id=inconnu', ['student' => 400, 'teacher' => 400, 'admin' => 400, 'refused' => 400]];
    }

    /** The sheet of a regulatory value and « Nouvelle valeur datée », on a value written for the test. */
    public function testTheScreensOfARegulatoryValue(): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get(EntityManagerInterface::class);
        $em->persist(RegulatoryFixtures::fromFile('social.smic_hourly', '2026-01-01', '12.02', unit: 'EUR/heure'));
        $em->flush();

        $screens = [
            '/teacher/regulatory/social.smic_hourly' => ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302],
            '/teacher/regulatory/social.smic_hourly/new' => ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302],
        ];
        foreach ($screens as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /**
     * The screens of a class, a student and a passage, on a school built for the test: last year's
     * CG1 names this year's CG2 as its next class, and ines.morel is in CG1 this year.
     */
    public function testTheScreensOfAClassAndOfAStudent(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['admin']);
        $martin = $this->account($client, self::ACCOUNTS['admin']);
        \assert($martin instanceof User);
        [, $lastCg1] = $this->buildYear($client, $martin, 2025, false);
        [, $cg1, $cg2] = $this->buildYear($client, $martin, 2026, true);
        $lastCg1->setNextClass($cg2);
        $client->getContainer()->get('doctrine')->getManager()->flush();
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['student']);
        $ines = (int) $this->account($client, self::ACCOUNTS['student'])?->getId();

        $teachers = ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302];
        $admins = ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302];
        $screens = [
            '/teacher/classes/'.$cg1->getId() => $teachers,
            '/teacher/classes/'.$lastCg1->getId() => $teachers,
            '/teacher/classes/'.$cg1->getId().'/dossiers' => $teachers,
            '/teacher/classes/'.$lastCg1->getId().'/dossiers' => $teachers,
            '/teacher/classes/'.$cg1->getId().'/missions' => $teachers,
            '/teacher/classes/'.$cg1->getId().'/tax-filings' => $teachers,
            '/teacher/classes/'.$cg1->getId().'/exams' => $teachers,
            '/teacher/classes/'.$lastCg1->getId().'/exams' => $teachers,
            // « Nouvelle épreuve » for a class of the current year only (step 6.1a).
            '/teacher/exams/new?class='.$cg1->getId() => $teachers,
            '/teacher/exams/new?class='.$lastCg1->getId() => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/students/'.$ines => $teachers,
            '/teacher/classes/promotion/'.$lastCg1->getId() => $teachers,
            '/teacher/classes/promotion/'.$lastCg1->getId().'/summary?step=2' => $teachers,
            '/teacher/classes/promotion/'.$cg1->getId() => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/admin/classes/'.$cg1->getId() => $admins,
        ];
        foreach ($screens as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /**
     * A student's dossier (lot 1, steps 1.1, 1.2a and 1.2b): ines.morel holds it, prof.durand teaches her
     * class this year, prof.martin - an administrator - does not: no administrator enters a
     * student's dossier outside their classes. Its plan of accounts, journals and third parties included.
     */
    public function testTheScreensOfADossier(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['teacher']);
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['admin']);
        $martin = $this->account($client, self::ACCOUNTS['admin']);
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $durand = $this->account($client, self::ACCOUNTS['teacher']);
        \assert($durand instanceof User);
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($cg1, $durand, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $client->getContainer()->get('doctrine')->getManager()->flush();
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['student']);
        $ines = $this->account($client, self::ACCOUNTS['student']);
        \assert($ines instanceof User);
        $saved = $this->savedDossier(DossierKind::Student, $ines, $client->getContainer()->get(SchoolYearRepository::class)->findCurrent());
        $this->installPlan($saved);
        $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): void {
            $structure = $client->getContainer()->get(AnalyticStructure::class);
            $structure->createAxis($saved, 'CENTRES', 'Centres d’analyse', 'test');
            $axis = $client->getContainer()->get(AnalyticAxisRepository::class)->findOneBy(['code' => 'CENTRES']) ?? throw new \LogicException('The axis was created.');
            $structure->createSection($axis, 'ATELIER', 'Atelier', 'test');
        });
        $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): void {
            $bank = $client->getContainer()->get(AccountRepository::class)->findOneByNumber($saved, '512100');
            $client->getContainer()->get(EntityManagerInterface::class)->persist(new Journal($saved, 'BQ1', 'Crédit Coopératif', JournalType::Bank, $bank));
            $scierie = new ThirdParty($saved, 'F0001', ThirdPartyKind::Supplier, 'Scierie du Haut-Forez');
            $scierie->keepOn($client->getContainer()->get(AccountRepository::class)->findOneByNumber($saved, '401000'), '401SCIE');
            $client->getContainer()->get(EntityManagerInterface::class)->persist($scierie);
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            $draft = new TemplateDraft();
            [$draft->code, $draft->label, $draft->journal] = ['VIRSCIE', 'Virement à la Scierie', 'BQ1'];
            $draft->lines = [new TemplateLineDraft('401SCIE', '', '', 'debit', 'typed')];
            $sheet = $client->getContainer()->get(TemplateSheet::class);
            $sheet->create($saved, $sheet->check($draft, $saved) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            $subscription = new SubscriptionDraft();
            [$subscription->label, $subscription->template, $subscription->day, $subscription->firstMonth, $subscription->occurrences, $subscription->pattern, $subscription->target] = ['Virement mensuel', 'VIRSCIE', '10', '2026-02-01', '6', 'VIR-{MM}', 'pending'];
            $subscriptions = $client->getContainer()->get(SubscriptionSheet::class);
            $subscriptions->create($saved, $subscriptions->check($subscription, $saved) ?? throw new \LogicException(implode(' ', $subscription->errors)), 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            $asset = new FixedAssetDraft();
            [$asset->code, $asset->label, $asset->account, $asset->depreciationAccount, $asset->acquiredOn, $asset->inServiceOn, $asset->price, $asset->method, $asset->years] = ['M01', 'Scie à panneaux', '215400', '281500', '2026-01-10', '2026-01-10', 1_850_000, 'linear', '8'];
            $assets = $client->getContainer()->get(FixedAssetSheet::class);
            $assets->create($saved, $assets->check($asset, $saved) ?? throw new \LogicException(implode(' ', $asset->errors)), 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
        });
        $subscriptionId = $client->getContainer()->get(DossierContext::class)->within($saved, static fn (): ?int => $client->getContainer()->get(EntrySubscriptionRepository::class)->findByDossier($saved)[0]->getId());
        $bodyId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): ?int {
            $client->getContainer()->get(PayrollPlanInstaller::class)->installStandard($saved, 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();

            return $client->getContainer()->get(PayrollBodyRepository::class)->findByDossier($saved)[0]->getId();
        });
        $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved, $ines): void {
            $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
            $client->getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
            $entityManager->flush();
            // The dossier applies IDCC 3222: the establishment's and the fiche's agreement fields are drawn (step 9A.3).
            $establishment = new PayrollEstablishment($saved, '8.69', '2.1', null, '151.67');
            $establishment->applyAgreement($client->getContainer()->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222'));
            $entityManager->persist($establishment);
            $paul = new Employee($saved, 'S001', 'Vasseur', 'Paul', Sex::Male, new \DateTimeImmutable('1988-02-11'), ContractType::Permanent, new \DateTimeImmutable('2012-09-03'));
            $entityManager->persist($paul);
            $entityManager->persist(new EmploymentTerms($paul, new \DateTimeImmutable('2012-09-03'), 'Chef d’atelier', '', true, WorkingTime::FullTime, '151.67', Money::cents(465_000), 'C-N8E1'));
            $entityManager->flush();
            // A validated payslip, for its PDF (step 4.4b).
            $book = $client->getContainer()->get(PayslipBook::class);
            $payslip = $book->record($paul, $book->month($saved), PayslipElements::fromArray([]), PayslipAdjustments::none());
            $entityManager->flush();
            self::assertNull($book->validate($payslip, $ines));
            // The DSN of March filed on the simulated social portal (step 13.1): its acknowledgement.
            $entityManager->persist(self::monthlyFiling($saved, '2026-04-02'));
            $entityManager->persist(self::leaveFiling($saved));
            $entityManager->persist(self::contractEndFiling($saved));
            $entityManager->flush();
        });
        $monthPaid = $client->getContainer()->get(DossierContext::class)->within($saved, static fn (): string => $client->getContainer()->get(PayslipBook::class)->lastClosed($saved)?->getMonth()->format('Y-m') ?? $saved->getDossierDate()->format('Y-m'));
        $entry = $client->getContainer()->get(DossierContext::class)->within($saved, static fn (): Entry => $client->getContainer()->get(Ledger::class)->draft($saved, new EntryDraft('BQ1', new \DateTimeImmutable('2026-01-20'), 'VIR-SCIE', 'Virement Scierie', [
            EntryLineDraft::debit('401000', Money::cents(1_000), '', 'F0001'),
            EntryLineDraft::credit('512100', Money::cents(1_000)),
        ]), 'test'));
        $documentId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved, $ines): ?int {
            $path = tempnam(sys_get_temp_dir(), 'piece');
            \assert(\is_string($path));
            file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
            $document = $client->getContainer()->get(Documents::class)->deposit($saved, new UploadedFile($path, 'FA-2601-0012.pdf', null, null, true), DocumentType::PurchaseInvoice, $ines);
            $client->getContainer()->get(EntityManagerInterface::class)->flush();

            return $document->getId();
        });
        $salesId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): ?int {
            $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
            $customer = new ThirdParty($saved, 'C0019', ThirdPartyKind::Customer, 'Girard, Jean et Anne');
            $customer->keepOn($client->getContainer()->get(AccountRepository::class)->findOneByNumber($saved, '411000'), '411GIRA');
            $entityManager->persist($customer);
            $article = new ArticleDraft();
            [$article->code, $article->designation, $article->unit, $article->salePrice, $article->vatRate, $article->revenueAccount, $article->stockTracked] = ['PF001', 'Fenêtre chêne', 'pièce', '1380', '20', '701000', true];
            $articles = $client->getContainer()->get(ArticleSheet::class);
            $articles->create($saved, $articles->check($article, $saved) ?? throw new \LogicException(implode(' ', $article->errors)), 'test');
            $entityManager->flush();
            $quote = new SalesDocumentDraft();
            [$quote->customer, $quote->date] = ['C0019', '2026-01-20'];
            $quote->readLines([['article' => 'PF001', 'designation' => 'Fenêtre chêne', 'unit' => 'pièce', 'quantity' => '2', 'unitPrice' => '1380', 'discount' => '', 'rate' => '20']]);
            $sales = $client->getContainer()->get(SalesDocuments::class);
            $document = $sales->create($saved, SalesDocumentType::Quote, $sales->check($quote, $saved, SalesDocumentType::Quote) ?? throw new \LogicException(implode(' ', $quote->errors)), 'test');
            $entityManager->flush();

            return $document->getId();
        });
        [$orderId, $receiptId] = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): array {
            $order = new SalesDocumentDraft();
            [$order->customer, $order->date] = ['F0001', $saved->getDossierDate()->format('Y-m-d')];
            $order->readLines([['article' => '', 'designation' => 'Chêne avivé 27 mm', 'unit' => 'm³', 'quantity' => '1,8', 'unitPrice' => '1150', 'discount' => '5', 'rate' => '20']]);
            $sales = $client->getContainer()->get(SalesDocuments::class);
            $document = $sales->create($saved, SalesDocumentType::PurchaseOrder, $sales->check($order, $saved, SalesDocumentType::PurchaseOrder) ?? throw new \LogicException(implode(' ', $order->errors)), 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
            $sales->validate($document, 'test');
            $receipt = $sales->transform($document, SalesDocumentType::Receipt, 'test');
            $client->getContainer()->get(EntityManagerInterface::class)->flush();

            return [$document->getId(), $receipt->getId()];
        });
        $studyId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): ?int {
            $studies = $client->getContainer()->get(CostStudies::class);
            $study = $studies->create($saved, 'Coûts du trimestre', $client->getContainer()->get(AnalyticAxisRepository::class)->findOneBy(['code' => 'CENTRES']), '2026-01-01', '2026-03-31', 'test')['study'] ?? throw new \LogicException('The study was created.');
            self::assertSame([], $studies->save($study, ['label' => 'Coûts du trimestre', 'start' => '2026-01-01', 'end' => '2026-03-31', 'directAccounts' => '601', 'labourRate' => 3_200, 'comment' => ''], [
                ['section' => 'ATELIER', 'role' => 'production', 'key' => '', 'unit' => 'heure', 'quantity' => '10'],
            ], [['article' => 'PF001', 'produced' => '2', 'sold' => '1', 'price' => '138000', 'hours' => '1', 'materials' => '', 'units' => 'ATELIER:1']], 'test'));

            return $study->getId();
        });
        $budgetId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): ?int {
            // The smoke dossier holds one article: it stands for the material too.
            $budgets = $client->getContainer()->get(Budgets::class);
            $budget = $budgets->create($saved, 'Budget du trimestre', '2026-04', '3', 'test')['budget'] ?? throw new \LogicException('The budget was created.');
            self::assertSame([], $budgets->saveForecast($budget, ['label' => 'Budget du trimestre', 'firstMonth' => '2026-04', 'months' => '3', 'comment' => ''], ['firstYear' => '2024', 'seasons' => '4', 'basis' => 'moving', 'observations' => '10;12;9;14;11;13;10;15', 'horizon' => '4'], 'test'));
            self::assertSame([], $budgets->saveProducts($budget, [['article' => 'PF001', 'price' => '138000', 'initial' => '2', 'materials' => 'PF001:1', 's0' => '8', 's1' => '9', 's2' => '7', 'f0' => '2', 'f1' => '2', 'f2' => '2']], '', 'test'));
            self::assertSame([], $budgets->saveMaterials($budget, [['article' => 'PF001', 'price' => '1480', 'initial' => '120', 'safety' => '50', 'delay' => '10', 'orderCost' => '4500', 'rate' => '12', 'quantity' => '']], '', 'test'));
            self::assertSame([], $budgets->saveCash($budget, ['vatRate' => '20', 'collection0' => '100', 'payment1' => '100'], ['cash' => '500000', 'equity' => '500000'], ['personnel.0' => '100000'], [['label' => 'Machine', 'date' => '2026-05-10', 'amount' => '1000000', 'years' => '5']], '', 'test'));
            self::assertSame([], $budgets->saveStatements($budget, ['PF001' => '90000'], '25', '', 'test'));
            self::assertSame([], $budgets->saveVariances($budget, '1', [['article' => 'PF001', 'quantity' => '7', 'revenue' => '980000']], 'PF001', '8', [['label' => 'Bois', 'kind' => 'direct', 'stdQuantity' => '12', 'stdPrice' => '1480', 'actualQuantity' => '100', 'actualCost' => '150000']], '', 'test'));

            return $budget->getId();
        });
        $investmentId = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): ?int {
            $studies = $client->getContainer()->get(InvestmentStudies::class);
            $study = $studies->create($saved, 'Centre d’usinage', 'test')['study'] ?? throw new \LogicException('The study was created.');
            self::assertSame([], $studies->saveProject($study, ['label' => 'Centre d’usinage', 'amount' => '10000000', 'years' => '5', 'residual' => '', 'workingCapital' => '500000', 'discountRate' => '10', 'taxRate' => '25', 'comment' => ''], array_fill(0, 5, '6000000'), array_fill(0, 5, '2000000'), 'test'));
            self::assertSame([], $studies->saveFinancing($study, ['loanCapital' => '8000000', 'loanRate' => '5', 'loanYears' => '4', 'loanMode' => 'annuity', 'rent' => '2500000', 'leaseYears' => '5', 'option' => '100000', 'contribution' => '2000000', 'openingCash' => '1000000'], '', 'test'));

            return $study->getId();
        });
        $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): void {
            $works = $client->getContainer()->get(InventoryWorks::class);
            $exercise = $works->exercise($saved) ?? throw new \LogicException('An exercise to inventory.');
            self::assertSame([], $works->save($saved, $exercise, InventoryWorkKind::Accruals, [['nature' => 'cca', 'label' => 'Assurances', 'account' => '616100', 'amount' => '120000', 'from' => '2026-10-01', 'to' => '2027-09-30']], 'test')['errors']);
            self::assertSame([], $works->save($saved, $exercise, InventoryWorkKind::Loans, [['label' => 'Emprunt', 'account' => '164000', 'capital' => '1000000', 'rate' => '400', 'start' => '2025-06-30', 'months' => '1', 'periods' => '24', 'mode' => 'annuity']], 'test')['errors']);
            $client->getContainer()->get(EntityManagerInterface::class)->flush();
        });
        $countId = $client->getContainer()->get(DossierContext::class)->within($saved, static fn (): ?int => $client->getContainer()->get(StockCounts::class)->open($saved, $saved->getDossierDate(), 'Dépôt principal', 'test')->getId());
        [$statementId, $statementLineId, $ruleId] = $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved): array {
            $journal = $client->getContainer()->get(JournalRepository::class)->findOneByCode($saved, 'BQ1') ?? throw new \LogicException('BQ1');
            $statement = $client->getContainer()->get(BankStatements::class)->import($journal, 1, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31'), Money::zero(), "20/01/2026;CHQ SCIERIE;10,00;\n31/01/2026;FRAIS TENUE DE COMPTE;24,00;\n", 'releve.csv', 'test');
            $rule = $client->getContainer()->get(BankRules::class)->save($saved, null, 'FRAIS TENUE', '627800', '', '', 'test');

            return [$statement->getId(), $statement->getLines()[1]->getId(), $rule->getId()];
        });
        $paymentId = $client->getContainer()->get(DossierContext::class)->within($saved, static fn (): ?int => $client->getContainer()->get(Payments::class)->record($saved, new PaymentRequest(PaymentDirection::Receipt, PaymentMethod::Cheque, 'C0019', 'BQ1', $saved->getDossierDate(), '1234567', Money::cents(12_000)), 'test')->getId());
        // An invoice on the simulated platform (step 6.3d): written as the platform keeps it, the quote standing for the invoice.
        $client->getContainer()->get(DossierContext::class)->within($saved, static function () use ($client, $saved, $salesId, $documentId): void {
            $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
            $sale = $entityManager->find(SalesDocument::class, $salesId) ?? throw new \LogicException('The quote.');
            $key = $client->getContainer()->get(DossierFiles::class)->storeContents((int) $saved->getId(), 'einvoices', 'pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
            $xml = (string) file_get_contents(\dirname(__DIR__).'/Fixtures/EInvoicing/FA-2611-0457.xml');
            $einvoice = EInvoice::issued($sale, 'FV-2026-0001', new \DateTimeImmutable('2026-01-20'), '999412736', '512904331', $xml, $key, 'FX-2026-000001', $saved->getDossierDate(), null, new \DateTimeImmutable('2026-11-28 10:00'));
            $entityManager->persist($einvoice);
            $entityManager->persist(new EInvoiceStatus($einvoice, LifecycleStatus::Deposited, $saved->getDossierDate(), StatusEmitter::Platform));
            // A supplier's invoice the platform made available (step 6.3g), on the pièce deposited above.
            $piece = $entityManager->find(Document::class, $documentId) ?? throw new \LogicException('The pièce.');
            $received = EInvoice::received($piece, 'FA-2611-0457', new \DateTimeImmutable('2026-01-12'), '512904337', '999412736', $xml, 'FX-2026-000002', $saved->getDossierDate(), new \DateTimeImmutable('2026-11-28 10:00'));
            $entityManager->persist($received);
            $entityManager->persist(new EInvoiceStatus($received, LifecycleStatus::MadeAvailable, $saved->getDossierDate(), StatusEmitter::Platform));
            $entityManager->flush();
        });
        $dossier = (int) $saved->getId();
        $point = $client->getContainer()->get(RestorePoints::class)->pose($saved, 'Avant validation', $ines, new \DateTimeImmutable('2026-11-28 10:00'));
        $pointId = (int) $point->getId();
        self::assertTrue($client->getContainer()->get(RestoreRunner::class)->preparePoint($pointId, new \DateTimeImmutable('2026-11-28 10:00')));

        $holders = ['student' => 200, 'teacher' => 200, 'admin' => 404, 'refused' => 302];
        $screens = [
            '', '/company',
            '/accounting/accounts', '/accounting/accounts?class=6&q=achats', '/accounting/accounts/601000',
            '/accounting/accounts/new', '/accounting/accounts/import', '/accounting/accounts/export.csv',
            '/accounting/accounts/search?q=51', '/accounting/journals', '/accounting/journals/new', '/accounting/journals/BQ1',
            '/accounting/third-parties', '/accounting/third-parties?kind=supplier&q=scie', '/accounting/third-parties/F0001',
            '/accounting/third-parties/new', '/accounting/third-parties/import', '/accounting/third-parties/export.csv',
            '/accounting/accounts/search?q=401S',
            '/accounting/entry', '/accounting/entry?journal=BQ1&period=2026-01-01', '/accounting/entries/'.$entry->getId(),
            '/accounting/templates', '/accounting/templates/new', '/accounting/templates/VIRSCIE',
            '/accounting/subscriptions', '/accounting/subscriptions/new', '/accounting/subscriptions/'.$subscriptionId,
            '/accounting/brouillard', '/accounting/brouillard/export.csv', '/accounting/consultation', '/accounting/consultation?account=401SCIE',
            '/accounting/consultation?account=512100&scope=validated', '/accounting/consultation/export.xlsx?account=512100',
            '/accounting/consultation/peek?account=401SCIE', '/accounting/entries', '/accounting/entries?journal=BQ1&period=2026-01-01',
            '/accounting/entries/export.csv?journal=BQ1', '/accounting/entries/'.$entry->getId().'?return=/d/'.$saved->getId().'/accounting/brouillard',
            '/accounting/editions/journals', '/accounting/editions/journals?journal=BQ1&scope=validated', '/accounting/editions/journals.pdf',
            '/accounting/editions/journals/export.xlsx', '/accounting/editions/general-ledger', '/accounting/editions/general-ledger?account_from=4&account_to=5',
            '/accounting/editions/general-ledger.pdf', '/accounting/editions/general-ledger/export.csv', '/accounting/editions/trial-balance',
            '/accounting/editions/trial-balance?from=2026-02-01', '/accounting/editions/trial-balance.pdf', '/accounting/editions/trial-balance/export.xlsx',
            '/accounting/editions/third-party-balance', '/accounting/editions/third-party-balance?kind=supplier', '/accounting/editions/third-party-balance.pdf',
            '/accounting/editions/third-party-balance/export.csv', '/accounting/editions/aged-balance', '/accounting/editions/aged-balance?kind=supplier',
            '/accounting/editions/aged-balance.pdf?kind=supplier', '/accounting/editions/aged-balance/export.xlsx',
            '/search', '/search?q=ach', '/search?q=401SCIE&here=/d/'.$saved->getId().'/accounting/brouillard',
            '/accounting/lettering', '/accounting/lettering?account=401SCIE', '/accounting/lettering?account=401SCIE&all=1&auto=amount',
            '/accounting/lettering?account=401000', '/accounting/opening', '/accounting/opening?exercise=2026',
            '/users', '/audit', '/audit?role=teacher&action=accounting.entry_validated&q=ACH', '/audit/export.csv', '/audit/export.xlsx',
            '/closing/periods', '/closing/periods?exercise=2025', '/closing/exercise',
            '/closing/fec', '/closing/fec?exercise=2026', '/closing/fec/download', '/assets', '/assets/new', '/assets/M01', '/assets/M01/disposal',
            '/assets/dotations', '/assets/statement', '/assets/statement.pdf',
            '/closing/inventory', '/closing/inventory/reversals', '/closing/inventory/stocks', '/closing/inventory/receivables',
            '/closing/inventory/securities', '/closing/inventory/accruals', '/closing/inventory/provisions', '/closing/inventory/conversion',
            '/closing/inventory/loans',
            '/closing/statements', '/closing/statements?scope=validated', '/closing/statements/income', '/closing/statements/intermediate',
            '/closing/statements/trial-balance', '/closing/statements/annex', '/closing/statements/posts/BM', '/closing/statements.pdf',
            '/tax/vat', '/tax/vat/settings', '/tax/vat/des', '/tax/vat/2026-01-01', '/tax/vat/2026-01-01/ca3', '/tax/vat/2026-01-01/liquidation',
            '/tax/calendar', '/tax/portal', '/tax/portal/vat/2026-01-01',
            '/tax/corporate', '/tax/corporate/losses', '/tax/corporate/allocation', '/tax/corporate/tax', '/tax/corporate/payments',
            '/tax/portal/corporate/2026/balance',
            '/tax/liasse', '/tax/liasse/2050', '/tax/liasse/2051', '/tax/liasse/2052', '/tax/liasse/2053', '/tax/liasse/2054', '/tax/liasse/2055', '/tax/liasse/2056', '/tax/liasse/2057', '/tax/liasse/2059', '/tax/liasse/2058',
            '/tax/liasse/controls', '/tax/portal/liasse',
            '/payroll/items', '/payroll/items/new', '/payroll/items/2200', '/payroll/bodies', '/payroll/bodies/new',
            '/payroll/bodies/'.$bodyId, '/payroll/establishment', '/payroll/agreement',
            '/payroll/employees', '/payroll/employees?state=present&q=vas', '/payroll/employees/new', '/payroll/employees/S001',
            '/payroll/employees/S001?from=2012-09-03',
            '/payroll/employees/register', '/payroll/employees/register.pdf', '/payroll/employees/S001/formalities',
            '/payroll/employees/S001/contract.pdf', '/payroll/social-portal/dpae/S001', '/payroll/employees/S001/exit',
            '/payroll/payslips', '/payroll/payslips/S001', '/payroll/payslips/S001/payslip.pdf',
            '/payroll/employees/S001/payslips', '/payroll/employees/S001/payslips/'.$monthPaid.'.pdf',
            '/payroll/employees/S001/absences', '/payroll/employees/S001/year-to-date?year=2026',
            '/payroll/editions', '/payroll/editions/book', '/payroll/editions/bodies', '/payroll/editions/charges', '/payroll/editions/provision',
            '/payroll/editions/journal.pdf', '/payroll/editions/detail?item=1000', '/payroll/entries',
            '/payroll/declarations', '/payroll/declarations/dsn.pdf', '/payroll/declarations/schedule', '/payroll/social-portal/monthly/'.$monthPaid, '/payroll/social-portal/filings/DSN-2026-000001', '/payroll/social-portal/filings/DSN-2026-000001/receipt.pdf', '/payroll/social-portal/filings/DSN-2026-000001/file', '/payroll/social-portal/filings/DSN-2026-000001/file.txt', '/payroll/declarations/events', '/payroll/social-portal/sick-leave', '/payroll/social-portal/return/DSN-2026-000009', '/payroll/social-portal/contract-end', '/payroll/social-portal/contract-end?employee=S001', '/payroll/social-portal/filings/DSN-2026-000009', '/payroll/social-portal/filings/DSN-2026-000009/receipt.pdf', '/payroll/social-portal/filings/DSN-2026-000009/file', '/payroll/social-portal/filings/DSN-2026-000010/attestation.pdf', '/payroll/payslips/export.xlsx',
            '/documents', '/documents?state=to_process&q=fa', '/documents/einvoices/settings', '/documents/einvoices/issued', '/documents/einvoices/issued?todo=1&status=200', '/documents/einvoices/statuses', '/documents/einvoices/statuses?mandatory=1', '/documents/einvoices/ereporting', '/documents/platform/issued/FV-2026-0001', '/documents/platform/issued/FV-2026-0001/facturx', '/documents/einvoices/received', '/documents/einvoices/received?todo=1&status=203', '/documents/platform/received/'.$documentId, '/documents/new', '/documents/'.$documentId, '/documents/'.$documentId.'/file',
            '/inventory/articles', '/inventory/articles?q=fen', '/inventory/articles/export.csv', '/inventory/articles/new', '/inventory/articles/PF001',
            '/inventory/stock', '/inventory/stock?view=below&at=2026-01-31', '/inventory/stock/export.csv', '/inventory/stock/movements',
            '/inventory/stock/movements?kind=entry&q=pf', '/inventory/stock/movements/new', '/inventory/stock/movements/new?article=PF001&kind=entry',
            '/inventory/stock/PF001', '/inventory/stock/PF001?at=2026-01-15',
            '/inventory/stock/counts', '/inventory/stock/counts/new', '/inventory/stock/counts/'.$countId,
            '/sales/customers', '/sales/customers?q=gir', '/sales/quote', '/sales/order', '/sales/invoice', '/sales/credit_note', '/sales/deposit',
            '/sales/quote/new', '/sales/invoice/new', '/sales/documents/'.$salesId, '/sales/documents/'.$salesId.'.pdf',
            '/purchases/suppliers', '/purchases/suppliers?q=scie', '/purchases/price_request', '/purchases/purchase_order', '/purchases/receipt',
            '/purchases/purchase_order/new', '/purchases/invoices', '/purchases/invoices?view=uninvoiced', '/purchases/documents/'.$orderId, '/purchases/documents/'.$receiptId, '/purchases/documents/'.$orderId.'.pdf',
            '/bank/statements', '/bank/statements?journal=BQ1', '/bank/statements/import', '/bank/statements/import?journal=BQ1', '/bank/statements/'.$statementId.'/export.csv',
            '/bank/reconciliation/'.$statementId, '/bank/reconciliation/'.$statementId.'?line='.$statementLineId, '/bank/reconciliation/'.$statementId.'/state.pdf',
            '/bank/rules', '/bank/rules/new?pattern=FRAIS', '/bank/rules/'.$ruleId,
            '/payments/receipts', '/payments/receipts?method=cheque', '/payments/receipts/new', '/payments/receipts/new?party=C0019', '/payments/receipts/new?party=C0019&line='.$statementLineId, '/payments/disbursements/new?line='.$statementLineId,
            '/payments/receipts/deposit', '/payments/receipts/'.$paymentId, '/payments/disbursements', '/payments/disbursements/new?party=F0001',
            '/sales/schedule', '/sales/schedule?overdue=1', '/purchases/schedule', '/payments/disbursements/proposal', '/payments/disbursements/proposal?state=approved&until=2026-04-30',
            '/payments/disbursements/proposal/order', '/accounting/third-parties/C0019',
            '/take-away', '/restore-points', '/restore-points/new', '/restore-points/'.$pointId.'/return', '/restoring/state',
            '/analytics', '/analytics?axis=FAMILLES&scope=validated', '/analytics/ledger', '/analytics/ledger?section=POSE&from=2026-02-01',
            '/analytics/reconciliation', '/analytics/balance.csv', '/analytics/ledger.xlsx?section=ATELIER', '/analytics/reconciliation.xlsx',
            '/analytics/movements', '/analytics/structure', '/analytics/structure?key=LOCAUX', '/analytics/defaults',
            '/costs', '/costs/new', '/costs/'.$studyId, '/costs/'.$studyId.'/products', '/costs/'.$studyId.'/distribution.xlsx',
            '/costs/'.$studyId.'/costs.csv', '/costs/'.$studyId.'/results.xlsx', '/costs/'.$studyId.'/absorption.csv',
            '/costs/'.$studyId.'/partial', '/costs/'.$studyId.'/partial.xlsx', '/costs/'.$studyId.'/rational.csv',
            '/budgets', '/budgets/new', '/budgets/'.$budgetId, '/budgets/'.$budgetId.'/sales', '/budgets/'.$budgetId.'/supply',
            '/budgets/'.$budgetId.'/series.xlsx', '/budgets/'.$budgetId.'/coefficients.csv', '/budgets/'.$budgetId.'/forecast.xlsx',
            '/budgets/'.$budgetId.'/sales.csv', '/budgets/'.$budgetId.'/production.xlsx', '/budgets/'.$budgetId.'/needs.csv',
            '/budgets/'.$budgetId.'/wilson.xlsx', '/budgets/'.$budgetId.'/supply.csv', '/budgets/'.$budgetId.'/deliveries.xlsx',
            '/budgets/'.$budgetId.'/cash', '/budgets/'.$budgetId.'/statements', '/budgets/'.$budgetId.'/variances', '/budgets/'.$budgetId.'/actual',
            '/budgets/'.$budgetId.'/investments.xlsx', '/budgets/'.$budgetId.'/vat.csv', '/budgets/'.$budgetId.'/cash.xlsx', '/budgets/'.$budgetId.'/income.csv',
            '/budgets/'.$budgetId.'/balance.xlsx', '/budgets/'.$budgetId.'/turnover.csv', '/budgets/'.$budgetId.'/margin.xlsx', '/budgets/'.$budgetId.'/costs.csv', '/budgets/'.$budgetId.'/actual.xlsx',
            '/financial-analysis', '/financial-analysis/functional', '/financial-analysis/sig.xlsx', '/financial-analysis/retreated.csv',
            '/financial-analysis/caf.xlsx', '/financial-analysis/value-added.csv', '/financial-analysis/functional.xlsx', '/financial-analysis/indicators.csv',
            '/financial-analysis/ratios', '/financial-analysis/funding', '/financial-analysis/comparison', '/financial-analysis/comment',
            '/financial-analysis/ratios.xlsx',
            '/investments', '/investments/'.$investmentId, '/investments/'.$investmentId.'/financing', '/investments/'.$investmentId.'/plan',
            '/investments/'.$investmentId.'/flows.xlsx', '/investments/'.$investmentId.'/loan.csv', '/investments/'.$investmentId.'/comparison.xlsx', '/investments/'.$investmentId.'/plan.csv',
            '/sql', '/sql/schema', '/sql/database.sqlite',
            '/indicators', '/indicators?span=quarter', '/indicators?span=exercise', '/indicators/indicators.xlsx', '/indicators/months.csv?span=quarter',
            '/controls', '/accesses', '/accesses?role=teacher', '/accesses/export.csv', '/accesses/export.xlsx', '/flows',
            '/closing/statements/balance-sheet.xlsx', '/closing/statements/income.csv', '/closing/statements/intermediate.xlsx?scope=validated',
            '/assets/statement/export.xlsx', '/sales/schedule/export.xlsx', '/purchases/schedule/export.csv?overdue=1',
            '/sales/customers/export.xlsx', '/purchases/suppliers/export.csv?q=scie', '/sales/invoice/export.xlsx', '/purchases/purchase_order/export.csv',
            '/documents/export.xlsx?state=to_process', '/payments/receipts/export.xlsx', '/payments/disbursements/export.csv?method=transfer',
            '/payroll/employees/export.xlsx?state=present',
        ];
        foreach (array_map(static fn (string $path): string => '/d/'.$dossier.$path, $screens) as $url) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($holders, $actual, $url);
        }

        // The guided entry: hidden from the student at the default level (« Avertissements »), open to their teacher.
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/d/'.$dossier.'/accounting/entry/guided');
            $actual[$role] = $client->getResponse()->getStatusCode();
        }
        self::assertSame(['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302], $actual, '/accounting/entry/guided');

        // The detail of a CA3 line reads the calculation: the teacher's, not the student's at « Avertissements ».
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/d/'.$dossier.'/tax/vat/2026-01-01/lines/08');
            $actual[$role] = $client->getResponse()->getStatusCode();
        }
        self::assertSame(['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302], $actual, '/tax/vat/{start}/lines/08');

        // « Mode préparation » belongs to a template: on a student's pièce it is nobody's.
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/d/'.$dossier.'/documents/'.$documentId.'/prepare');
            $actual[$role] = $client->getResponse()->getStatusCode();
        }
        self::assertSame(['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302], $actual, '/documents/{id}/prepare');

        // Banque › Rapprochement opens on the statement to reconcile.
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/d/'.$dossier.'/bank/reconciliation');
            $actual[$role] = $client->getResponse()->getStatusCode();
        }
        self::assertSame(['student' => 302, 'teacher' => 302, 'admin' => 404, 'refused' => 302], $actual, '/bank/reconciliation');

        // The waiting page sends on to the dashboard when no return is running.
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/d/'.$dossier.'/restoring');
            $actual[$role] = $client->getResponse()->getStatusCode();
        }
        self::assertSame(['student' => 302, 'teacher' => 302, 'admin' => 404, 'refused' => 302], $actual, '/restoring');

        // At « Aucun filet » the student finds the figures (review 5.8): a calculation table does not export, the
        // N / N-1 view draws N-1 alone; « Réalisé » has nothing to find; the teacher exports as before.
        self::ensureKernelShutdown();
        $client = static::createClient();
        $student = $this->account($client, self::ACCOUNTS['student']);
        \assert($student instanceof User);
        $student->setAssistanceLevel(AssistanceLevel::None);
        $client->getContainer()->get('doctrine')->getManager()->flush();
        $exports = [
            '/costs/'.$studyId.'/distribution.xlsx' => 404, '/costs/'.$studyId.'/partial.csv' => 404,
            '/budgets/'.$budgetId.'/forecast.xlsx' => 404, '/budgets/'.$budgetId.'/cash.csv' => 404, '/budgets/'.$budgetId.'/actual.xlsx' => 200,
            '/financial-analysis/sig.xlsx' => 404, '/financial-analysis/functional.csv' => 404,
            '/investments/'.$investmentId.'/flows.xlsx' => 404, '/investments/'.$investmentId.'/loan.csv' => 404,
        ];
        foreach ($exports as $path => $status) {
            $actual = [];
            foreach (['student' => self::ACCOUNTS['student'], 'teacher' => self::ACCOUNTS['teacher']] as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', '/d/'.$dossier.$path);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame(['student' => $status, 'teacher' => 200], $actual, $path);
        }
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->submitLogin($client, self::ACCOUNTS['student']);
        $client->request('GET', '/d/'.$dossier.'/costs/'.$studyId);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.px-menubutton', 'No « Exporter » for a table the student fills.');
    }

    /**
     * A template of the library: prof.durand's own (prof.martin, an administrator, is not let into
     * it), and one of the common library, which every teacher reads and administrators delete.
     */
    public function testTheScreensOfATemplate(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['teacher']);
        $durand = $this->account($client, self::ACCOUNTS['teacher']);
        \assert($durand instanceof User);
        $ownTemplate = $this->savedDossier(DossierKind::Template, $durand);
        $own = (int) $ownTemplate->getId();
        $piece = $client->getContainer()->get(DossierContext::class)->within($ownTemplate, static function () use ($client, $ownTemplate, $durand): ?int {
            $path = tempnam(sys_get_temp_dir(), 'piece');
            \assert(\is_string($path));
            file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
            $document = $client->getContainer()->get(Documents::class)->deposit($ownTemplate, new UploadedFile($path, 'FA-2603-0187.pdf', null, null, true), DocumentType::PurchaseInvoice, $durand);
            $client->getContainer()->get(EntityManagerInterface::class)->flush();

            return $document->getId();
        });
        $common = (int) $this->savedDossier(DossierKind::Template, null)->getId();
        $mission = (int) $client->getContainer()->get(MissionSheet::class)->create($ownTemplate, 'Janvier', $durand, new \DateTimeImmutable('2026-11-28'))->getId();
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['admin']);
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['student']);
        $ines = $this->account($client, self::ACCOUNTS['student']);
        \assert($ines instanceof User);
        $student = (int) $this->savedDossier(DossierKind::Student, $ines)->getId();

        $table = [
            '/teacher/library/'.$own => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$own.'/delete' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$own.'/colleagues?q=ma' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$common => ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302],
            '/teacher/library/'.$common.'/delete' => ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302],
            '/teacher/library/'.$common.'/colleagues?q=ma' => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$student => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$own.'/distribute' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/'.$common.'/distribute' => ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302],
            '/teacher/library/'.$student.'/distribute' => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/documents/generator/'.$own => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/documents/statements/'.$own => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/documents/statements/'.$common => ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302],
            '/teacher/documents/statements/'.$student => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/d/'.$own.'/documents/'.$piece.'/prepare' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/d/'.$own.'/documents/'.$piece.'/prepare?slip=line.0.account' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/documents/generator/'.$common => ['student' => 404, 'teacher' => 404, 'admin' => 200, 'refused' => 302],
            '/teacher/documents/generator/'.$student => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/tasks' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/documents' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/referential' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/settings' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/einvoicing' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/assignments' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/library/missions/'.$mission.'/answer-key' => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
        ];
        foreach ($table as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /**
     * A FEC import's progress page (step 1.10b): prof.durand's, whose template is still being
     * written - his alone; prof.martin, an administrator, gets a 404, and nobody opens the template.
     */
    public function testTheProgressPageOfAFecImport(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['teacher']);
        $durand = $this->account($client, self::ACCOUNTS['teacher']);
        \assert($durand instanceof User);
        $template = $this->savedDossier(DossierKind::Template, $durand);
        $template->markImporting();
        $job = new FecImportJob($durand, $template, 'FEC.txt', "JournalCode\n", new \DateTimeImmutable('2026-01-01'), 120, 5, 12, 3, 0, 0, new \DateTimeImmutable('2026-11-28'));
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($job);
        $entityManager->flush();

        $table = [
            '/teacher/library/imports/'.$job->getId() => ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/d/'.$template->getId() => ['student' => 404, 'teacher' => 404, 'admin' => 404, 'refused' => 302],
        ];
        foreach ($table as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /**
     * A distribution (step 1.8c): prof.durand's, of the common library's template to BTS CG 1 -
     * its steps and its pages are his alone; prof.martin, an administrator, gets a 404.
     */
    public function testTheScreensOfADistribution(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['admin']);
        $martin = $this->account($client, self::ACCOUNTS['admin']);
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['teacher']);
        $durand = $this->account($client, self::ACCOUNTS['teacher']);
        \assert($durand instanceof User);
        $common = $this->savedDossier(DossierKind::Template, null);
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $cg1 = $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.');
        $distribution = new Distribution($common, $durand, $cg1, DistributionMode::Individual, new \DateTimeImmutable('2026-03-15'), new \DateTimeImmutable('2026-11-28'));
        $entityManager->persist($distribution);
        $entityManager->flush();
        $id = (int) $distribution->getId();
        $template = (int) $common->getId();
        $mission = $client->getContainer()->get(MissionSheet::class)->create($common, 'Mars', $durand, new \DateTimeImmutable('2026-11-28'));
        $now = new \DateTimeImmutable();
        $given = (int) $client->getContainer()->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now)->getId();

        $author = ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302];
        $readers = ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302];
        $table = [
            '/teacher/library/'.$template.'/distribute?class='.$cg1->getId() => $readers,
            '/teacher/library/'.$template.'/distribute/how?class='.$cg1->getId().'&step=1' => $readers,
            '/teacher/library/'.$template.'/distribute/summary?class='.$cg1->getId().'&step=1' => $readers,
            '/teacher/library/distributions/'.$id => $author,
            '/teacher/library/distributions/'.$id.'/withdraw' => $author,
            // No ready dossier yet: the reset sends back to the distribution's page.
            '/teacher/library/distributions/'.$id.'/reset' => ['student' => 404, 'teacher' => 303, 'admin' => 404, 'refused' => 302],
            // The follow-up of the mission given to it (step 2.10): the distribution's author's alone.
            '/teacher/missions/'.$given.'/follow' => $author,
            // Its compared correction (step 2.11b), by student and by error: the same author's alone.
            '/teacher/missions/'.$given.'/correction' => $author,
            '/teacher/missions/'.$given.'/correction?view=errors' => $author,
        ];
        foreach ($table as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /**
     * An exam session (lot 6, step 6.1a): prof.durand's, in BTS CG 1 - its sheet and its deletion are his
     * alone; prof.martin, an administrator, and the candidate get a 404. Before the start (step 6.1b), the
     * candidate's dossier leads her to the waiting page; her teachers read the dossier.
     */
    public function testTheScreensOfAnExam(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, self::ACCOUNTS['admin']);
        $martin = $this->account($client, self::ACCOUNTS['admin']);
        \assert($martin instanceof User);
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['student']);
        $ines = $this->account($client, self::ACCOUNTS['student']);
        $this->signOut($client);
        $this->submitLogin($client, self::ACCOUNTS['teacher']);
        $durand = $this->account($client, self::ACCOUNTS['teacher']);
        \assert($durand instanceof User && $ines instanceof User);
        $template = $this->savedDossier(DossierKind::Template, null);
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $cg1 = $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.');
        $ines = $entityManager->find(User::class, $ines->getId()) ?? throw new \LogicException('Signed in.');
        $mission = $client->getContainer()->get(MissionSheet::class)->create($template, 'Requêtes SQL sur le dossier', $durand, new \DateTimeImmutable('2026-11-28'));
        $now = new \DateTimeImmutable();
        $choices = new ExamChoices((int) $mission->getId(), 'mock', '', '120', $now->modify('+3 days')->format('Y-m-d'), '14:00', null, [], 'none', 'let_enter', '', []);
        $session = $client->getContainer()->get(ExamSessions::class)->prepare(ExamPlan::of($cg1, [$ines], $mission, $durand, $choices, $now), $durand, $now, str_repeat('9f', 16));
        $id = (int) $session->getId();
        foreach ($client->getContainer()->get(DistributionCopyRepository::class)->findPendingIds($session->getDistribution()) as $copyId) {
            $client->getContainer()->get(DistributionRunner::class)->make($copyId, $now);
        }
        $entityManager->clear();
        $candidate = $client->getContainer()->get(ExamCandidateRepository::class)->findBySession($entityManager->find(ExamSession::class, $id) ?? throw new \LogicException('Prepared.'))[0];
        $dossierId = (int) $candidate->getDossier()?->getId();

        $author = ['student' => 404, 'teacher' => 200, 'admin' => 404, 'refused' => 302];
        $table = [
            // prof.martin teaches no class here: the dossier is not his to open.
            '/d/'.$dossierId => ['student' => 302, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/d/'.$dossierId.'/exam' => ['student' => 200, 'teacher' => 302, 'admin' => 404, 'refused' => 302],
            '/d/'.$dossierId.'/exam/state' => ['student' => 200, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/exams/'.$id => $author,
            '/teacher/exams/'.$id.'/delete' => $author,
            '/teacher/exams/'.$id.'/live' => $author,
            '/teacher/exams/'.$id.'/after' => $author,
            '/teacher/exams/'.$id.'/journal' => $author,
            '/teacher/exams/'.$id.'/journal/export.csv' => $author,
            '/teacher/exams/'.$id.'/journal/export.xlsx' => $author,
            '/teacher/exams/'.$id.'/journal.pdf' => $author,
            // Before the start nothing is produced: the candidate is held at the waiting page, the author reads the sentence.
            '/d/'.$dossierId.'/exam/productions' => ['student' => 302, 'teacher' => 200, 'admin' => 404, 'refused' => 302],
            '/teacher/exams/'.$id.'/candidates/'.$candidate->getId().'/extend' => $author,
            '/teacher/classes/'.$cg1->getId().'/exams' => ['student' => 404, 'teacher' => 200, 'admin' => 200, 'refused' => 302],
            '/teacher/library/distributions/'.$session->getDistribution()->getId() => $author,
            // An exam's distribution is withdrawn with its exam only: the screen sends back.
            '/teacher/library/distributions/'.$session->getDistribution()->getId().'/withdraw' => ['student' => 404, 'teacher' => 303, 'admin' => 404, 'refused' => 302],
        ];
        foreach ($table as $url => $expected) {
            $actual = [];
            foreach (self::ACCOUNTS as $role => $login) {
                self::ensureKernelShutdown();
                $client = static::createClient();
                $this->submitLogin($client, $login);
                $client->request('GET', $url);
                $actual[$role] = $client->getResponse()->getStatusCode();
            }
            self::assertSame($expected, $actual, $url);
        }
    }

    /** @param array<string, int> $expected */
    #[DataProvider('screens')]
    public function testEachRoleGetsWhatTheTableSays(string $url, array $expected): void
    {
        $actual = [];
        foreach (self::ACCOUNTS as $role => $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', $url);
            $actual[$role] = $client->getResponse()->getStatusCode();
        }

        self::assertSame($expected, $actual);
    }

    public function testTheRefusedAccountIsSentToTheSignInPage(): void
    {
        $client = static::createClient();
        $this->submitLogin($client, self::ACCOUNTS['refused']);
        $client->request('GET', '/teacher');

        self::assertResponseRedirects('/login');
    }
}
