<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\JournalType;
use App\Enum\Dossier\DossierKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * ines.morel's dossier on 15/03/2026, its payroll ready (steps 4.6 and 13.1): 8,69 employees - the DSN of March is due on
 * 15/04/2026 -, one of them, Lucie Perrin (S010), at 2 730,00 with no rate sent (neutral rate) and no address on her
 * fiche. In a file of its own: ParaTest hands out files.
 */
trait PaysLuciePerrin
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    /** Her payslip of March, calculated then validated through the screens. */
    private function validatePayslip(KernelBrowser $client, Dossier $dossier): void
    {
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $crawler = $client->request('GET', $payslip);
        $client->submit($crawler->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects();
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier ready for the payroll's entries */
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
