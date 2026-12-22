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
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The « Absences » card under IDCC 787 (step 9B.4, art. 7.3): the guaranteed net is proposed and counted over the calendar
 * year. ines.morel's dossier on 15/03/2026, an assistant at coefficient 280 hired on 01/02/2010. Her arrest of
 * 26/01-13/02/2026 is on the validated January and February payslips: the agreement paid 29/01-13/02, 16 days of the
 * thirty of the year, the law would have 02/02-13/02 (12 days). In March, 09-31/03: 14 days left, the net from the 12th to
 * the 25th (10 working days, 70 h on 1221), then the law's 90 % from the 26th to the 31st (4 working days, 28 h on 1220).
 */
final class SickPayNetGuaranteeScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheGuaranteeOfTheNetIsProposedOverTheCalendarYear(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Guided);
        $payslip = $this->url($dossier, '/payroll/payslips/T07');
        $crawler = $client->request('GET', $payslip);
        $form = $crawler->filter('#payslip-elements')->form();
        $form['quantity[1210]'] = '119';
        $form['amount[1221]'] = '587,30';
        $form['absenceMethod'] = 'average_hours';
        $values = $form->getPhpValues();
        $values['sickLeave'] = ['from' => '2026-03-09', 'to' => '2026-03-31'];
        $client->request('POST', $payslip, $values + ['propose' => '1']);
        self::assertResponseRedirects($payslip);
        $crawler = $client->followRedirect();
        $form = $crawler->filter('#payslip-elements')->form();
        self::assertSame(['70', '28'], [$form['quantity[1221]']->getValue(), $form['quantity[1220]']->getValue()]);
        $card = $crawler->filter('.px-card')->reduce(static fn ($card): bool => str_contains($card->filter('.px-card__head')->text(''), 'Absences'))->text();
        self::assertStringContainsString('12/03 – 25/03', $card);
        self::assertStringContainsString('net garanti', $card);
        self::assertStringContainsString('26/03 – 31/03', $card);
        self::assertStringContainsString('légal 12, conventionnel depuis le 1er janvier 16', $card);
        self::assertStringContainsString('Net garanti', $crawler->filter('main')->html());
        self::assertStringContainsString('Retenu : la garantie du net', $card);
    }

    public function testTheLawIsTheFloorAndTheCountersStayTheSame(): void
    {
        // 800,00 of allowances for the 14 days: the law pays ten of them (16-25/03, 8 working days, 56 h) - 56 × 15,7249 =
        // 880,59, less 800,00 × 10 ÷ 14 = 571,43 = 309,16, more than the net asks for.
        [$client, $dossier] = $this->school(AssistanceLevel::Guided);
        $payslip = $this->url($dossier, '/payroll/payslips/T07');
        $values = $client->request('GET', $payslip)->filter('#payslip-elements')->form()->getPhpValues();
        \assert(\is_array($values['amount'] ?? null) && \is_array($values['quantity'] ?? null));
        $values['quantity']['1210'] = '119';
        $values['amount']['1221'] = '800,00';
        $values['absenceMethod'] = 'average_hours';
        $values['sickLeave'] = ['from' => '2026-03-09', 'to' => '2026-03-31'];
        $client->request('POST', $payslip, $values + ['propose' => '1']);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('309,16', $crawler->filter('tr[data-code="1221"]')->text());
        $card = $crawler->filter('.px-card')->reduce(static fn ($card): bool => str_contains($card->filter('.px-card__head')->text(''), 'Absences'))->text();
        self::assertStringContainsString('Retenu : le maintien légal', $card);
        self::assertStringContainsString('la loi est un minimum', $card);

        // Validated, March counts its 14 guaranteed days (16 + 14 = the year's 30) and the law's 16 (12 + 16), as if the
        // guarantee had been paid: nothing left for the agreement in May.
        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $book = $container->get(PayslipBook::class);
            [$desgranges] = $book->employeesOf($dossier, new \DateTimeImmutable('2026-03-01'));
            $march = $book->payslipOf($desgranges, new \DateTimeImmutable('2026-03-01'));
            \assert(null !== $march);
            self::assertNull($book->validate($march, 'test'));
            $container->get(EntityManagerInterface::class)->flush();
            $may = $container->get(SickPayProposals::class)->propose($desgranges, new \DateTimeImmutable('2026-05-01'), new SickLeave(new \DateTimeImmutable('2026-05-04'), new \DateTimeImmutable('2026-05-15')));
            self::assertSame([[28], [30]], [$may['counters']->legal, $may['counters']->agreement]);
            self::assertSame(['legal'], array_values(array_unique(array_map(static fn ($run): string => $run->right->origin->value, $may['proposal']->runs()))));
        });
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
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('0787'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['T07', 'Desgranges', 'Patrick', 'M', '1975-09-14'];
            [$draft->contractType, $draft->hiredOn] = ['permanent', '2010-02-01'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Assistant principal', '', 'non_executive', 'full_time', '280'];
            $draft->baseSalary = 265_000;
            $desgranges = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();

            // The arrest of 26/01-13/02/2026 on the January and February payslips, both validated.
            $book = $container->get(PayslipBook::class);
            $arrest = new SickLeave(new \DateTimeImmutable('2026-01-26'), new \DateTimeImmutable('2026-02-13'));
            foreach (['2026-01-01', '2026-02-01'] as $month) {
                $monthly = $book->record($desgranges, new \DateTimeImmutable($month), new PayslipElements(sickLeave: $arrest), PayslipAdjustments::none());
                $refusal = $book->validate($monthly, 'test', null, new \DateTimeImmutable($month)->modify('last day of this month'));
                \assert(null === $refusal, (string) $refusal);
                $entityManager->flush();
            }
            \assert(2 === \count($container->get(MonthlyPayslipRepository::class)->findValidatedMonths($desgranges)));
        });

        return [$client, $dossier];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
