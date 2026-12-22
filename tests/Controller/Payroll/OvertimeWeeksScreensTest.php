<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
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
 * The hours of overtime typed week by week (step 9B.5b) in ines.morel's dossier, March 2026: under IDCC 787 they fill the
 * hours at 10 %, 25 % and 50 %; a wrong rate typed by hand is a fault of the « Contrôles » card. Neither a part-time
 * employee, nor level 0, nor a dossier under IDCC 3222 has the field.
 */
final class OvertimeWeeksScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheWeeksFillTheRubriques(): void
    {
        [$client, $url] = $this->school(AssistanceLevel::Blocking, '0787');
        $form = $client->request('GET', $url)->filter('#payslip-elements')->form();
        $form['quantity[1110]'] = '9';
        $form['overtimeWeeks'] = '2 2 4 10';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();
        $form = $crawler->filter('#payslip-elements')->form();
        self::assertSame(['12', '4', '2', ''], [$form['quantity[1101]']->getValue(), $form['quantity[1100]']->getValue(), $form['quantity[1110]']->getValue(), $form['overtimeWeeks']->getValue()]);
        self::assertStringContainsString('191,47', $crawler->filter('tr[data-code="1101"]')->text());
        self::assertStringContainsString('aucun défaut', $crawler->filter('main')->text());

        // Left empty, what is typed on each rubrique stands: 14 h at the law's rate is a fault, which level B blocks.
        [$form['quantity[1101]'], $form['quantity[1100]'], $form['quantity[1110]']] = ['', '14', ''];
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('il en faut au moins 16,00 h avant une heure au taux légal', str_replace("\u{a0}", ' ', $crawler->filter('main')->text()));
        self::assertStringContainsString('un défaut, bloquant', $crawler->filter('main')->text());

        $form = $crawler->filter('#payslip-elements')->form();
        $form['overtimeWeeks'] = '4 six';
        $crawler = $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un nombre d’heures par semaine', $crawler->filter('#el-overtime-weeks_error')->text());
    }

    public function testAPartTimeEmployeeHasNoSuchField(): void
    {
        [$client, $url] = $this->school(AssistanceLevel::Guided, '0787', partTime: true);
        self::assertCount(0, $client->request('GET', $url)->filter('[name="overtimeWeeks"]'));
        self::assertResponseIsSuccessful();
    }

    public function testNeitherHasTheLevelWithoutHelp(): void
    {
        [$client, $url] = $this->school(AssistanceLevel::None, '0787');
        self::assertCount(0, $client->request('GET', $url)->filter('[name="overtimeWeeks"]'));
        self::assertResponseIsSuccessful();
    }

    public function testNorADossierUnderAConventionWithTheLegalPremiums(): void
    {
        [$client, $url] = $this->school(AssistanceLevel::Guided, '3222');
        $crawler = $client->request('GET', $url);
        self::assertCount(0, $crawler->filter('[name="overtimeWeeks"]'));
        self::assertCount(0, $crawler->filter('[name="quantity[1101]"]'));
        self::assertCount(1, $crawler->filter('[name="quantity[1100]"]'));
    }

    /** @return array{KernelBrowser, string} the client signed in as ines.morel, the address of the payslip */
    private function school(AssistanceLevel $level, string $idcc, bool $partTime = false): array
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
        $ines->setAssistanceLevel($level);
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $idcc, $partTime): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc($idcc));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['T06', 'Rivollier', 'Thomas', 'M', '1999-09-14'];
            [$draft->contractType, $draft->hiredOn] = ['permanent', '2025-09-01'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Assistant', '', 'non_executive', 'full_time', '0787' === $idcc ? '220' : 'N3E2'];
            $draft->baseSalary = 220_000;
            if ($partTime) {
                [$draft->workingTime, $draft->monthlyHours] = ['part_time', '104'];
            }
            $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
        });

        return [$client, '/d/'.$dossier->getId().'/payroll/payslips/T06'];
    }
}
