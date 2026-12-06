<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\JournalType;
use App\Enum\Dossier\DossierKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Repository\Regulatory\RegulatoryValueRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The fiche of the dossier's collective agreement and the agreement in the DSN's preparatory state (step 9A.5),
 * through HTTP: ines.morel's dossier on 15/03/2026 with Lucie Perrin (S010). Without agreement the fiche says so
 * and the DSN declares « 9999 »; under IDCC 3222 the fiche shows the grid in force that day (the 2025-03-01
 * accord: N3E2 at 1 830,00), each clause with its source, an administrator's correction not verified says
 * « à vérifier », and the DSN carries 3222, the category (Ouvriers et employés) and the level (coefficient 140).
 */
final class AgreementScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheFicheAndTheDsnWithAndWithoutAgreement(): void
    {
        [$client, $dossier] = $this->school();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $crawler = $client->request('GET', $payslip);
        $client->submit($crawler->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Aucune convention');
        $client->request('GET', $this->url($dossier, '/payroll/declarations'));
        self::assertSelectorTextContains('#dsn-establishment', '9999');
        self::assertSelectorTextContains('#dsn-agreement', '9999');
        self::assertSelectorTextNotContains('#dsn-agreement', 'coefficient');

        $this->attachAgreement($client, $dossier);

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Convention collective');
        $text = $this->text($client->getCrawler()->filter('main'));
        self::assertStringContainsString('IDCC 3222', $text);
        self::assertStringContainsString('1 830,00', $this->text($client->getCrawler()->filter('#clause-minimum_wage')), 'N3E2 in the accord of 2025-03-01, the one in force on 15/03/2026.');
        self::assertStringNotContainsString('1 848,00', $this->text($client->getCrawler()->filter('#clause-minimum_wage')), 'The grid of 1 May 2026 (1 848,00) is not yet in force.');
        self::assertCount(11, $client->getCrawler()->filter('[id^="clause-"]'));
        self::assertStringContainsString('pas de régime de branche', mb_strtolower($this->text($client->getCrawler()->filter('#clause-provident'))));
        self::assertStringContainsString('Légifrance', $text);
        self::assertSelectorNotExists('#clause-minimum_wage .px-badge');
        self::assertStringNotContainsString('à vérifier', $this->text($client->getCrawler()->filter('#clause-holiday_bonus')));

        $this->correctHolidayBonusUnverified($client);
        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertStringContainsString('à vérifier', $this->text($client->getCrawler()->filter('#clause-holiday_bonus')));
        self::assertStringContainsString('25 %', $this->text($client->getCrawler()->filter('#clause-holiday_bonus')), 'The correction is the value in force.');

        $client->request('GET', $this->url($dossier, '/payroll/declarations'));
        self::assertSelectorTextContains('#dsn-establishment', '3222');
        $block = $this->text($client->getCrawler()->filter('#dsn-agreement'));
        self::assertStringContainsString('3222', $block);
        self::assertStringContainsString('Ouvriers et employés', $block);
        self::assertStringContainsString('Niveau 3, échelon 2 (coefficient 140)', $block);
        $client->request('GET', $this->url($dossier, '/payroll/declarations/dsn.pdf?month=2026-03'));
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    private function text(\Symfony\Component\DomCrawler\Crawler $node): string
    {
        return (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $node->text());
    }

    private function attachAgreement(KernelBrowser $client, Dossier $dossier): void
    {
        $container = $client->getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $dossier): void {
            $agreement = $container->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222') ?? throw new \LogicException('Installed by the sync.');
            $container->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier)?->applyAgreement($agreement);
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $terms = $employee->getTerms()[0];
            $terms->describe($terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(), $terms->getBaseSalary(), 'N3E2');
            $container->get(EntityManagerInterface::class)->flush();
        });
    }

    private function correctHolidayBonusUnverified(KernelBrowser $client): void
    {
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $base = $container->get(RegulatoryValueRepository::class)->findForKey('agreement.idcc_3222.holiday_bonus')[0] ?? throw new \LogicException('Installed by the sync.');
        $administrator = $entityManager->getRepository(User::class)->findOneBy(['login' => 'prof.martin']) ?? throw new \LogicException('prof.martin');
        $entityManager->persist(RegulatoryValue::byAdministrator($base, ['form' => 'percent_of_leave_pay', 'rate' => '25.00', 'paid_with' => 'leave_taken'], new \DateTimeImmutable('2026-01-01'), null, null, false, 'Correction de test.', $administrator, new \DateTimeImmutable('2026-12-06 10:00')));
        $entityManager->flush();
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier with Lucie Perrin (S010) and no agreement yet */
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
        $ines->setAssistanceLevel(AssistanceLevel::Guided);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $dossier): void {
            $this->installPlan($dossier);
            $entityManager = $container->get(EntityManagerInterface::class);
            $accounts = $container->get(AccountRepository::class);
            $entityManager->persist(new Journal($dossier, 'OD', 'Opérations diverses', JournalType::General, null));
            $entityManager->persist(new Journal($dossier, 'BQ', 'Banque', JournalType::Bank, $accounts->findOneByNumber($dossier, '512000')));
            $entityManager->persist(new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67'));
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S010', 'Perrin', 'Lucie', 'F', '1994-06-12'];
            $draft->nir = '294067511200100';
            [$draft->contractType, $draft->hiredOn] = ['permanent', '2021-09-01'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime] = ['Comptable', '', 'non_executive', 'full_time'];
            $draft->baseSalary = 273_000;
            $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
        });

        return [$client, $dossier];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
