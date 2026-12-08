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
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The « Absences » card of the payslip through HTTP (step 9A.9a): ines.morel's dossier on 15/03/2026 under IDCC 3222,
 * the standard plan with its conventional rubriques, Damien Fournier, worker N1 hired on 11/10/2021. His arrest of
 * 26/01-13/02/2026 is on his validated January and February payslips: the agreement paid 29/01-13/02 (16 days at
 * 100 % after three days of waiting), the law would have 02/02-13/02 (12 days at 90 % after seven) - the counters of
 * March. The March arrest, 09-18/03 (Monday to Wednesday): the agreement's 100 % from the 12th, 5 working days, 35 h on
 * 1221; 8 working days absent. The proposal is never offered at level 0.
 */
final class SickPayScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheProposalFillsTheHoursAndReadsTheValidatedPayslips(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Guided);
        $payslip = $this->url($dossier, '/payroll/payslips/S009');
        $crawler = $client->request('GET', $payslip);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Absences');

        $form = $crawler->filter('#payslip-elements')->form();
        $form['amount[1221]'] = '214,90';
        // The monthly hours, chosen in the list (2026-12-08): on the month's real hours the net cap takes the whole maintien.
        $form['absenceMethod'] = 'average_hours';
        $values = $form->getPhpValues();
        $client->request('POST', $payslip, $values + ['propose' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Le premier et le dernier jour de l’arrêt sont à saisir');

        $values['sickLeave'] = ['from' => '2026-03-09', 'to' => '2026-03-18'];
        $client->request('POST', $payslip, $values + ['propose' => '1']);
        self::assertResponseRedirects($payslip);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('body', 'Maintien de salaire proposé et bulletin de Damien Fournier calculé');
        $form = $crawler->filter('#payslip-elements')->form();
        self::assertSame(['35', '214,90', '2026-03-09', '2026-03-18'], [$form['quantity[1221]']->getValue(), $form['amount[1221]']->getValue(), $form['sickLeave[from]']->getValue(), $form['sickLeave[to]']->getValue()]);
        $card = $crawler->filter('.px-card')->reduce(static fn ($card): bool => str_contains($card->filter('.px-card__head')->text(''), 'Absences'))->text();
        self::assertStringContainsString('proposé par la convention', $card);
        self::assertStringContainsString('12/03 – 18/03', $card);
        self::assertStringContainsString('1221', $card);
        self::assertStringContainsString('8 jours ouvrés', $card);
        self::assertStringContainsString('légal 12, conventionnel 16', $card);
        // 35 h at 100 % of 1 824,00 ÷ 151,67 = 12,0261: 420,91 − 214,90 = 206,01.
        self::assertStringContainsString('206,01', $crawler->filter('tr[data-code="1221"]')->text());
    }

    public function testNeverAtLevelZero(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::None);
        $payslip = $this->url($dossier, '/payroll/payslips/S009');
        $crawler = $client->request('GET', $payslip);
        self::assertSelectorTextContains('main', 'Premier jour de l’arrêt');
        self::assertSelectorNotExists('button[name="propose"]');

        $values = $crawler->filter('#payslip-elements')->form()->getPhpValues();
        $values['sickLeave'] = ['from' => '2026-03-09', 'to' => '2026-03-18'];
        $client->request('POST', $payslip, $values + ['propose' => '1']);
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier */
    private function school(AssistanceLevel $level): array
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
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S009', 'Fournier', 'Damien', 'M', '1985-12-03'];
            [$draft->contractType, $draft->hiredOn] = ['permanent', '2021-10-11'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Aide-menuisier', '', 'non_executive', 'full_time', 'N1'];
            $draft->baseSalary = 182_400;
            $fournier = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();

            // The arrest of 26/01-13/02/2026 on the January and February payslips, both validated.
            $book = $container->get(PayslipBook::class);
            $arrest = new SickLeave(new \DateTimeImmutable('2026-01-26'), new \DateTimeImmutable('2026-02-13'));
            foreach (['2026-01-01', '2026-02-01'] as $month) {
                $monthly = $book->record($fournier, new \DateTimeImmutable($month), new PayslipElements(sickLeave: $arrest), PayslipAdjustments::none());
                $refusal = $book->validate($monthly, 'test', null, new \DateTimeImmutable($month)->modify('last day of this month'));
                \assert(null === $refusal, (string) $refusal);
                $entityManager->flush();
            }
            \assert(2 === \count($container->get(MonthlyPayslipRepository::class)->findValidatedMonths($fournier)));
        });

        return [$client, $dossier];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
