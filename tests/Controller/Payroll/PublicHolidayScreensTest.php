<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The guaranteed public holidays on the screens (step 9D.4): ines.morel's dossier under IDCC 1979 in July 2026, H10 at 2 047,55 for 39
 * hours a week since 2 June 2020, their payslips of April and May validated, H12 a seasonal contract from 1 June to 30 September.
 */
final class PublicHolidayScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheChoiceOfTheCompensationAndTheCount(): void
    {
        [$client, $dossier] = $this->school();
        $url = '/d/'.$dossier->getId().'/payroll/payslips/H10';
        $crawler = $client->request('GET', $url);
        $card = self::text($crawler->filter('#payslip-elements'));
        self::assertStringContainsString('14 juillet, 14/07/2026 (férié)', $card);
        // April and May: Easter Monday, 8 and 25 May off, Ascension given back as rest; 1 May worked is besides them.
        self::assertStringContainsString('Jours garantis de l’année : 4 sur 6 avant ce mois.', $card);
        self::assertStringContainsString('Repas dus : 22 jours × 2 = 44', $card);
        $select = $crawler->filter('select[name="publicHolidays[2026-07-14]"]');
        self::assertSame(['off', 'worked_paid', 'worked_rest', 'rest', 'rest_paid', 'rest_rest'], $select->filter('option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));

        // Worked and paid, with the meals of the day proposed in the same gesture.
        $form = $crawler->selectButton('Salarié nourri')->form();
        self::assertSame('off', $form['publicHolidays[2026-07-14]']->getValue());
        $form['publicHolidays[2026-07-14]'] = 'worked_paid';
        $form['quantity[1102]'] = '6';
        $form['quantity[1110]'] = '2';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Repas dus : 23 jours × 2 = 46', self::text($crawler->filter('#payslip-elements')));
        foreach (['1411' => '200,10', '1105' => '282,50', '1102' => '106,70', '1110' => '44,46', '1155' => '107,54'] as $code => $amount) {
            self::assertStringContainsString($amount, self::text($crawler->filter('tr[data-code="'.$code.'"]')), (string) $code);
        }
        self::assertStringContainsString('2 788,85', self::text($crawler->filter('main')));

        // Given back as rest: the line goes, the meals stay.
        $form = $crawler->filter('#payslip-elements')->form();
        self::assertSame('worked_paid', $form['publicHolidays[2026-07-14]']->getValue());
        $form['publicHolidays[2026-07-14]'] = 'worked_rest';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-code="1155"]'));
        self::assertStringContainsString('200,10', self::text($crawler->filter('tr[data-code="1411"]')));

        // A day the list does not have is refused, the card kept.
        $values = $crawler->filter('#payslip-elements')->form()->getPhpValues();
        $values['publicHolidays'] = ['2026-07-14' => 'worked'];
        $client->request('POST', $url, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un choix de la liste.', self::text($client->getCrawler()->filter('#payslip-elements')));

        // The fiche of the agreement counts the validated payslips: two days left of six, and July once validated.
        $agreement = '/d/'.$dossier->getId().'/payroll/agreement';
        $row = static fn (Crawler $crawler): array => $crawler->filter('#clause-public_holidays tbody')->last()->filter('tr')->each(static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => self::text($cell)));
        self::assertSame([['Marchal Hugo', '02/06/2021', '6', '3', '0', '1', '2']], $row($client->request('GET', $agreement)));
        $this->validate($client, $dossier, 'H10', '2026-07-01');
        self::assertSame([['Marchal Hugo', '02/06/2021', '6', '3', '0', '2', '1']], $row($client->request('GET', $agreement)));
    }

    /** Before nine months, a season gives no guaranteed day: the holiday worked is said, nothing is compensated. */
    public function testASeasonalContract(): void
    {
        [$client, $dossier] = $this->school();
        $base = '/d/'.$dossier->getId().'/payroll/';
        $crawler = $client->request('GET', $base.'payslips/H12');
        self::assertSame(['off', 'worked', 'rest'], $crawler->filter('select[name="publicHolidays[2026-07-14]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertStringContainsString('Aucun jour garanti avant le 01/03/2027', self::text($crawler->filter('#payslip-elements')));

        // On the fiche: the season, and eight months of the seasons before open the right on 1 July.
        $crawler = $client->request('GET', $base.'employees/H12');
        $form = $crawler->filter('#employee-form')->form();
        self::assertSame(['yes', ''], [$form['seasonal']->getValue(), $form['seasonMonthsBefore']->getValue()]);
        $form['seasonMonthsBefore'] = 'huit';
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un nombre de mois entiers (4)', self::text($client->getCrawler()->filter('main')));
        $form['seasonMonthsBefore'] = '8';
        $client->submit($form);
        self::assertResponseRedirects();
        $crawler = $client->request('GET', $base.'payslips/H12');
        self::assertCount(6, $crawler->filter('select[name="publicHolidays[2026-07-14]"] option'));
        self::assertStringContainsString('sur 2 avant ce mois', self::text($crawler->filter('#payslip-elements')), 'Four months of twelve: two days.');

        $client->request('GET', $base.'employees/H12/contract.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    private function validate(KernelBrowser $client, Dossier $dossier, string $number, string $month): void
    {
        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $number, $month): void {
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, $number) ?? throw new \LogicException($number);
            $payslip = $container->get(MonthlyPayslipRepository::class)->findOne($employee, new \DateTimeImmutable($month)) ?? throw new \LogicException($month);
            self::assertNull($container->get(PayslipBook::class)->validate($payslip, 'test'));
            $container->get(EntityManagerInterface::class)->flush();
        });
    }

    private static function text(Crawler $node): string
    {
        return (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $node->text());
    }

    /** @return array{KernelBrowser, Dossier} */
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
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year, 'Hôtel des Hautes Fourmes');
        $dossier->moveDate(new \DateTimeImmutable('2026-07-20'), new \DateTimeImmutable('2026-12-06 10:00'));
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-06 10:00'));
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '169.00');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            foreach ([['H10', 'Marchal', 'Hugo', 'permanent', '2020-06-02', '', ''], ['H12', 'Faure', 'Léo', 'fixed_term', '2026-06-01', '2026-09-30', 'yes']] as [$number, $lastName, $firstName, $type, $hiredOn, $endsOn, $seasonal]) {
                $draft = new EmployeeDraft();
                [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->birthPlace] = [$number, $lastName, $firstName, 'M', '1999-04-18', 'Montbrison (42)'];
                [$draft->contractType, $draft->hiredOn, $draft->hireTime, $draft->contractEndsOn, $draft->fixedTermReason, $draft->seasonal] = [$type, $hiredOn, '08:30', $endsOn, 'Emploi à caractère saisonnier (L1242-2, 3°)', $seasonal];
                [$draft->jobTitle, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Barman', 'non_executive', 'full_time', 'III-2'];
                $draft->baseSalary = 204_755;
                $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
                $entityManager->flush();
            }
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'H10') ?? throw new \LogicException('H10');
            $book = $container->get(PayslipBook::class);
            foreach (['2026-04-01' => [], '2026-05-01' => ['2026-05-01' => PublicHolidayEntry::WorkedPaid, '2026-05-14' => PublicHolidayEntry::WorkedRest]] as $month => $holidays) {
                $payslip = $book->record($employee, new \DateTimeImmutable($month), new PayslipElements(absenceMethod: AbsenceMethod::RealHours, publicHolidays: $holidays), PayslipAdjustments::none());
                $entityManager->flush();
                self::assertNull($book->validate($payslip, 'test'));
                $entityManager->flush();
            }
        });

        return [$client, $dossier];
    }
}
