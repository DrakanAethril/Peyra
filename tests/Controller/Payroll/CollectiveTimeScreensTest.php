<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\ContractType;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * A collective time of 39 hours on the screens (step 9D.2): ines.morel's dossier under IDCC 1979 in March 2026, H07 at 2 047,55
 * for 39 hours a week - 13,50 an hour, 17,33 hours at 14,85 = 257,35 - who becomes a full time of 35 hours on the fiche.
 */
final class CollectiveTimeScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testThePayslipOfThirtyNineHours(): void
    {
        [$client, $dossier] = $this->school();
        $url = '/d/'.$dossier->getId().'/payroll/payslips/H07';
        $crawler = $client->request('GET', $url);
        self::assertStringContainsString('Heures au-delà de la 39e, semaine par semaine', self::text($crawler->filter('#payslip-elements')));
        $form = $crawler->filter('#payslip-elements')->form();
        $form['overtimeWeeks'] = '5 2';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();

        // 6 h × 16,20 = 97,20; 1 h × 20,25 = 20,25; the gross, 2 047,55 + 257,35 + 97,20 + 20,25 = 2 422,35.
        foreach (['1000' => ['151,67', '2 047,55'], '1105' => ['17,33', '257,35'], '1102' => ['97,20'], '1110' => ['20,25']] as $code => $expected) {
            foreach ($expected as $figure) {
                self::assertStringContainsString($figure, self::text($crawler->filter('tr[data-code="'.$code.'"]')), (string) $code);
            }
        }
        $main = self::text($crawler->filter('main'));
        self::assertStringContainsString('2 422,35', $main);
        self::assertStringContainsString('17,33 h structurelles et 7,00 h du mois', $main);
        self::assertStringContainsString('Horaire mensuel169,00 h', $main);
    }

    /**
     * The meals of March 2026 (step 9D.3), 22 working days: proposed, taken by a button, changed by hand. 44 × 4,25 = 187,00; with
     * two days off, 40; then 42 provided and 2 compensated, 178,50 and 8,50.
     */
    public function testTheMealsAreProposedAndMayBeChanged(): void
    {
        [$client, $dossier] = $this->school();
        $url = '/d/'.$dossier->getId().'/payroll/payslips/H07';
        $crawler = $client->request('GET', $url);
        self::assertStringContainsString('Repas dus : 22 jours × 2 = 44', self::text($crawler->filter('#payslip-elements')));

        $form = $crawler->selectButton('Salarié nourri')->form();
        $client->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('187,00', self::text($crawler->filter('tr[data-code="1411"]')));
        self::assertStringContainsString('187,00', self::text($crawler->filter('tr[data-code="4000"]')));
        self::assertStringContainsString('44 repas fournis', self::text($crawler->filter('main')));
        // The provident of the branch on the same gross (step 9D.5): 2 047,55 + 280,86 + 187,00 = 2 515,41, 0,43 % each.
        self::assertStringContainsString('10,82', self::text($crawler->filter('tr[data-code="2052"]')));

        // Two days not paid typed in the same gesture: the proposal counts them.
        $form = $crawler->selectButton('Repas indemnisés')->form();
        $form['quantity[1200]'] = '15,6';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-code="1411"]'));
        self::assertStringContainsString('170,00', self::text($crawler->filter('tr[data-code="1420"]')));
        self::assertStringContainsString('Repas dus : 20 jours × 2 = 40', self::text($crawler->filter('#payslip-elements')));

        $form = $crawler->filter('#payslip-elements')->form();
        $form['quantity[1200]'] = '';
        $form['quantity[1411]'] = '42';
        $form['quantity[1420]'] = '2';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('178,50', self::text($crawler->filter('tr[data-code="1411"]')));
        self::assertStringContainsString('8,50', self::text($crawler->filter('tr[data-code="1420"]')));
        self::assertStringContainsString('42 repas fournis et 2 repas indemnisés', self::text($crawler->filter('main')));

        // Nothing is written by itself: without a number, the card says so.
        $form = $crawler->filter('#payslip-elements')->form();
        [$form['quantity[1411]'], $form['quantity[1420]']] = ['', ''];
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-code="1411"], tr[data-code="1420"], tr[data-code="4000"]'));
        self::assertStringContainsString('aucun repas sur le bulletin', self::text($crawler->filter('main')));
    }

    /**
     * A whole payslip of IDCC 1979 passes the « Contrôles » and is validated at level B (step 9D.5): nothing is missing from it. At
     * 13,54 € an hour, the grid of III-2: (2 053,61 + 187,00) ÷ 151,67 = 14,7730, × 1,10 = 16,2503, × 17,33 = 281,62; the gross,
     * 2 522,23, and 0,43 % of it for the provident on each side, 10,85.
     */
    public function testAWholePayslipIsValidatedAtLevelB(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Blocking, 205_361);
        $url = '/d/'.$dossier->getId().'/payroll/payslips/H07';
        $client->request('GET', $url);
        $client->submit($client->getCrawler()->selectButton('Salarié nourri')->form());
        $crawler = $client->followRedirect();
        self::assertStringNotContainsString('Bulletin incomplet', self::text($crawler->filter('main')));

        $client->request('POST', $url.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        $main = self::text($client->followRedirect()->filter('main'));
        self::assertStringNotContainsString('en défaut', $main);
        $crawler = $client->request('GET', $url);
        self::assertCount(0, $crawler->filter('form[action$="/validate"]'), 'Validated.');
        self::assertStringContainsString('10,85', self::text($crawler->filter('tr[data-code="2052"]')));

        $client->request('GET', $url.'/payslip.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    public function testTheFicheTakesBothFullTimes(): void
    {
        [$client, $dossier] = $this->school();
        $url = '/d/'.$dossier->getId().'/payroll/employees/H07';
        $crawler = $client->request('GET', $url);
        $main = self::text($crawler->filter('main'));
        self::assertStringContainsString('Temps plein : 169,00 h par mois, ou 151,67 h à 35 heures par semaine.', $main);
        self::assertStringContainsString('Taux horaire : 13,5000 € (2 047,55 ÷ 151,67 h). Les 17,33 h structurelles sont payées en plus, majorées.', $main);

        $form = $crawler->filter('#employee-form')->form();
        self::assertSame('169,00', $form['monthlyHours']->getValue());
        $form['monthlyHours'] = '160';
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Un temps plein fait ici 169,00 h par mois', self::text($client->getCrawler()->filter('main')));
        $form['monthlyHours'] = '151,67';
        $client->submit($form);
        self::assertResponseRedirects();
        $main = self::text($client->request('GET', $url)->filter('main'));
        self::assertStringNotContainsString('structurelles', $main);

        // Their payslip has no structural hour, and their overtime starts at the 36th hour.
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/payroll/payslips/H07');
        self::assertStringContainsString('Heures au-delà de la 35e', self::text($crawler->filter('#payslip-elements')));
        self::assertCount(0, $crawler->filter('tr[data-code="1105"]'));
    }

    /** Terms dated before the clause on the working time (1 April 2007): the legal full time is still one (step 15.1). */
    public function testTheFicheTakesTheLegalFullTimeOnTermsOlderThanTheClause(): void
    {
        [$client, $dossier] = $this->school();
        $url = '/d/'.$dossier->getId().'/payroll/employees/H07';
        $form = $client->request('GET', $url)->filter('#employee-form')->form();
        $form['hiredOn'] = '2006-01-02';
        $client->submit($form);
        self::assertResponseRedirects();
        $crawler = $client->request('GET', $url);
        self::assertStringContainsString('Temps plein : 169,00 h par mois, ou 151,67 h à 35 heures par semaine.', self::text($crawler->filter('main')));

        $form = $crawler->filter('#employee-form')->form();
        self::assertSame('169,00', $form['monthlyHours']->getValue());
        $form['monthlyHours'] = '151,67';
        $client->submit($form);
        self::assertResponseRedirects();
        self::assertSame('151,67', $client->request('GET', $url)->filter('#employee-form')->form()['monthlyHours']->getValue());
        self::assertNotNull($client->getContainer()->get(EmployeeSheet::class)->overtimeBands($dossier, new \DateTimeImmutable('2006-01-02')), 'What the contract reads.');
        $client->request('GET', $url.'/contract.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    /** A fixed-term contract that went on past its first term: the contract gives both (step 15.1); without one, its end alone. */
    public function testTheContractSaysTheFirstTerm(): void
    {
        [$client, $dossier] = $this->school();
        $text = $this->contract($client, $dossier, null, '2025-11-30');
        self::assertStringContainsString('pour une durée déterminée, du 01/09/2025 au 30/11/2025, pour le motif suivant : Remplacement. Au-delà de ce terme initial, il se poursuit jusqu’au 31/01/2026 : par un renouvellement, prévu au contrat ou par un avenant soumis au salarié avant ce terme (article L1243-13 du Code du travail) ; ou, si le contrat n’a pas de terme précis', $text);

        foreach ([null, '2026-01-31'] as $same) {
            $text = $this->contract($client, $dossier, null, $same, true);
            self::assertStringContainsString('du 01/09/2025 au 31/01/2026, pour le motif suivant : Remplacement. À son terme', $text);
            self::assertStringNotContainsString('terme initial', $text);
        }
    }

    public function testTheContractSaysTheHours(): void
    {
        [$client, $dossier] = $this->school();
        $text = $this->contract($client, $dossier);
        self::assertStringContainsString('39 heures par semaine, soit 169,00 h par mois, dont 17,33 h supplémentaires. Les autres heures supplémentaires demandées', $text);
        self::assertStringContainsString('2 047,55 € pour 151,67 h de travail, versé à la fin de chaque mois, avec son bulletin de paie. S’y ajoutent chaque mois 17,33 h supplémentaires, majorées de 10 % par la convention collective.', $text);

        $text = $this->contract($client, $dossier, '151.67');
        self::assertStringContainsString('à temps plein, 151,67 h par mois : la durée légale, et non l’horaire collectif de l’établissement, plus long. Les heures supplémentaires demandées par l’employeur sont majorées selon la convention collective.', $text);
        self::assertStringContainsString('2 047,55 € pour 151,67 h de travail, versé', $text);
        self::assertStringNotContainsString('S’y ajoutent', $text);

        $client->request('GET', '/d/'.$dossier->getId().'/payroll/employees/H07/contract.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    private function contract(KernelBrowser $client, Dossier $dossier, ?string $hours = null, ?string $initialTerm = null, bool $fixedTerm = false): string
    {
        $container = $client->getContainer();

        return $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $hours, $initialTerm, $fixedTerm): string {
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'H07') ?? throw new \LogicException('H07');
            if ($fixedTerm || null !== $initialTerm) {
                $employee->contract(ContractType::FixedTerm, new \DateTimeImmutable('2025-09-01'), null, null, new \DateTimeImmutable('2026-01-31'), 'Remplacement', null, null, null, null === $initialTerm ? null : new \DateTimeImmutable($initialTerm));
            }
            $terms = $employee->getTerms()[0];
            if (null !== $hours) {
                $terms = clone $terms;
                (new \ReflectionProperty($terms, 'monthlyHours'))->setValue($terms, $hours);
            }
            $agreement = $container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979') ?? throw new \LogicException('Installed.');
            $clauses = AgreementTerms::at($agreement, $container->get(RegulatoryReader::class)->at($employee->getHiredOn()));
            $pay = new PayslipEmployee('', false, $employee->getContractType(), $terms->getMonthlyHours(), $terms->getBaseSalary(), null, $employee->getHiredOn());

            return self::words(strip_tags($container->get(Environment::class)->render('payroll/hiring/contract.pdf.html.twig', [
                'pdf' => true, 'dossier' => $dossier, 'company' => $dossier->getCompany(), 'employee' => $employee, 'nir' => null, 'terms' => $terms,
                'collective_hours' => '169.00', 'bodies' => [], 'agreement' => $agreement, 'agreement_level' => $agreement->getLevel('III-2'),
                'agreement_category' => null, 'trial_renewal_months' => null, 'modality' => null, 'overtime' => $clauses->overtimeBands(), 'pay' => $pay->under($clauses),
            ])));
        });
    }

    private static function text(Crawler $node): string
    {
        return self::words($node->text());
    }

    private static function words(string $text): string
    {
        return (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', html_entity_decode($text));
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier with H07 at 39 hours */
    private function school(AssistanceLevel $level = AssistanceLevel::Guided, int $salary = 204_755): array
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
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $salary): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '169.00');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('1979'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate, $draft->birthPlace] = ['H07', 'Brun', 'Kevin', 'M', '1999-04-18', 'Montbrison (42)'];
            [$draft->contractType, $draft->hiredOn, $draft->hireTime] = ['permanent', '2025-09-01', '08:30'];
            [$draft->jobTitle, $draft->status, $draft->workingTime, $draft->agreementLevel] = ['Cuisinier', 'non_executive', 'full_time', 'III-2'];
            $draft->baseSalary = $salary;
            $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
        });

        return [$client, $dossier];
    }
}
