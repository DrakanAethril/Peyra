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

    public function testTheFicheOf787ShowsItsForms(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier, '0787', '450');

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertCount(9, $client->getCrawler()->filter('[id^="clause-"]'));
        $clause = fn (string $type): string => $this->text($client->getCrawler()->filter('#clause-'.$type));
        // Accord n° 48, in force on 15/03/2026: 450 at 44 409,66 a year, 3 700,81 a month.
        self::assertStringContainsString('valeur de base (131,54 €)', $clause('minimum_wage'));
        self::assertStringContainsString('44 409,66 3 700,81', $clause('minimum_wage'));
        self::assertStringContainsString('47 801,00 3 983,42', $clause('minimum_wage'));
        self::assertStringContainsString('six jours ouvrables', $clause('seniority_bonus'));
        self::assertStringContainsString('au-delà, elle est réduite comme le salaire', $clause('seniority_bonus'));
        self::assertStringContainsString('15 ans et plus15', $clause('seniority_bonus'));
        self::assertStringContainsString('Toutes les catégories', $clause('sick_pay'));
        self::assertStringContainsString('l’année civile', $clause('sick_pay'));
        self::assertStringContainsString('La carence compte dans les jours de la période.', $clause('sick_pay'));
        self::assertStringContainsString('80 % du salaire brut dès le 31e jour', $clause('provident'));
        self::assertStringContainsString('jusqu’au coefficient 329', $clause('trial_period'));
        self::assertStringContainsString('Sans plafond.', $clause('dismissal_indemnity'));
        self::assertStringContainsString('1/2 mois de salaire, plus 1/10 mois par année complète dès la 6e, sur le dernier salaire mensuel brut, prime d’ancienneté comprise', $clause('retirement_indemnity'));
        self::assertStringContainsString('à vérifier', $clause('overtime_bands'), 'Art. 8.2.3.2 to confirm.');
        self::assertStringContainsString('10 % de la 36e à la 39e heure (taux de la convention), puis le taux du Code du travail', $clause('overtime_bands'));
        self::assertStringContainsString('repos de remplacement. Un accord écrit', $clause('overtime_bands'));
    }

    /** Step 9C.1: every form of 1486 on its fiche, and the modality of the working time on the employee's. */
    public function testTheFicheOf1486ShowsItsFormsAndTheEmployeeHasAModality(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier, '1486', 'E2.3');

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertCount(13, $client->getCrawler()->filter('[id^="clause-"]'));
        $clause = fn (string $type): string => $this->text($client->getCrawler()->filter('#clause-'.$type));
        self::assertStringContainsString('21 ans et plus, Ingénieurs et cadres (IC)65 %75 %80 %', $clause('apprentice_pay'));
        self::assertStringContainsString('forfait de 218 jours par an 120 %, 122 % au niveau IC2.3', $clause('working_time_forfaits'));
        self::assertStringContainsString('variations comprises dans la limite de 10 %, 219 jours par an au plus 115 %', $clause('working_time_forfaits'));
        self::assertStringContainsString('ou rémunération annuelle supérieure à deux plafonds annuels', $clause('working_time_forfaits'));
        self::assertStringContainsString('l’indemnité compensatrice d’un départ comprise', $clause('holiday_bonus'));
        self::assertStringContainsString('Sans carence.', $clause('sick_pay'));
        self::assertStringContainsString('0,74 % de la tranche 1 et 1,13 % de la tranche 2, dont au moins 50 % à la charge de l’employeur', $clause('provident'));
        self::assertStringContainsString('sa part de la prévoyance de branche compte dans ce minimum', $clause('provident'));
        self::assertStringContainsString('au moins 50 %', $clause('health'));
        self::assertStringContainsString('à vérifier', $clause('health'));
        self::assertStringContainsString('jusqu’au coefficient 250', $clause('trial_period'));
        self::assertStringContainsString('à partir du coefficient 275', $clause('trial_period'));
        self::assertStringContainsString('à partir du coefficient 400', $clause('notice'));
        self::assertStringContainsString('L’ancienneté totale donne le taux de toutes les années.', $clause('dismissal_indemnity'));
        self::assertStringContainsString('sur le douzième des douze derniers mois', $clause('retirement_indemnity'));
        self::assertStringNotContainsString('dernier salaire', $clause('retirement_indemnity'));

        $page = $this->url($dossier, '/payroll/employees/S010');
        $crawler = $client->request('GET', $page);
        $client->submit($crawler->filter('#employee-form')->form(['birthPlace' => 'Montbrison (42)', 'hireTime' => '08:00', 'workingTimeModality' => 'modalite_1']));
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertSame('modalite_1', $crawler->filter('#workingTimeModality option[selected]')->attr('value'));
        self::assertStringContainsString('Modalité 1, standard', $crawler->filter('#workingTimeModality')->text());
        $client->request('GET', $page.'/contract.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    /** Steps 9D.1 to 9D.5: every form of 1979 on its fiche, on 15/03/2026. */
    public function testTheFicheOf1979ShowsItsForms(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier, '1979', 'III-2');

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertCount(12, $client->getCrawler()->filter('[id^="clause-"]'));
        $clause = fn (string $type): string => $this->text($client->getCrawler()->filter('#clause-'.$type));
        self::assertStringContainsString('13,54', $clause('minimum_wage'));
        self::assertStringNotContainsString('13,81', $clause('minimum_wage'), 'The grid of 1 November 2026 is not yet in force.');
        self::assertStringContainsString('4,25 €', $clause('meal_benefit'), 'The minimum garanti of the day, 4,35 from 1 June.');
        self::assertStringContainsString('0,86 %', $clause('provident'));
        self::assertStringContainsString('17,33 h supplémentaires chaque mois', $clause('overtime_bands'));
        self::assertStringNotContainsString('pas encore', $clause('overtime_bands'));
        // The meals are paid since step 9D.3; what no official source read settles is said.
        self::assertStringContainsString('propose le nombre de repas', $clause('meal_benefit'));
        // Read on the BOSS (step 9D.5): no more « à vérifier »; the days at the CFA, and the debated point of the overtime rate.
        self::assertStringNotContainsStringIgnoringCase('à vérifier', $clause('meal_benefit'));
        self::assertStringContainsString('ni les jours de CFA d’un apprenti', $clause('meal_benefit'));
        self::assertStringContainsString('86-45.353', $clause('meal_benefit'));
        self::assertStringContainsString('RG 25/00259', $clause('meal_benefit'));
        self::assertStringContainsString('il ne tient ni le contingent ni le repos de remplacement', $clause('overtime_bands'));
        self::assertStringNotContainsString('pas encore', $clause('meal_benefit'));
        self::assertStringContainsString('chaque jour férié du mois se choisit parmi les éléments du mois', $clause('public_holidays'));
        self::assertStringNotContainsString('pas encore', $clause('public_holidays'));
        self::assertStringNotContainsString('pas encore', $this->text($client->getCrawler()->filter('main')));
        self::assertStringContainsString('8 jours', $clause('notice'));
        self::assertStringContainsString('I-1', $clause('trial_period'));

        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        self::assertStringNotContainsString('Bulletin incomplet', $this->text($client->followRedirect()->filter('main')));
    }

    /** Steps 9E.1 to 9E.4: the clauses of 2216 on its fiche, the level that follows and the trial on the employee's, the bonus of December. */
    public function testTheScreensOf2216(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier, '2216', '2A');

        $client->request('GET', $this->url($dossier, '/payroll/agreement'));
        self::assertResponseIsSuccessful();
        self::assertCount(9, $client->getCrawler()->filter('[id^="clause-"]'));
        $clause = fn (string $type): string => $this->text($client->getCrawler()->filter('#clause-'.$type));
        self::assertStringContainsString('5 %', $clause('paid_break'));
        self::assertStringContainsString('10 jours', $clause('annual_bonus'));
        self::assertStringContainsString('0,31 %', $clause('provident'));
        self::assertStringContainsString('aucun', $clause('trial_period'));
        self::assertStringContainsString('6 par accord entre les parties', $clause('trial_period'));
        self::assertStringContainsString('La carence tombe dans ces cas', $clause('sick_pay'));
        self::assertStringContainsString('elle est due au prorata sur le dernier bulletin', $clause('annual_bonus'));
        self::assertStringNotContainsString('pas encore', $this->text($client->getCrawler()->filter('main')));

        $fiche = $this->url($dossier, '/payroll/employees/S010');
        $crawler = $client->request('GET', $fiche);
        self::assertStringContainsString('Passer au niveau 2 B le 01/03/2022', $this->text($crawler->filter('main')));
        $client->submit($crawler->filter('#employee-form')->form(['birthPlace' => 'Montbrison (42)', 'hireTime' => '08:00', 'trialPeriod' => '2 mois renouvelable']));
        self::assertStringContainsString('La convention ne prévoit pas de renouvellement de l’essai des', $this->text($client->getCrawler()->filter('main')));

        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        self::assertStringNotContainsString('jours d’absence non neutres', $this->text($client->request('GET', $payslip)->filter('main')), 'March has no bonus.');
        self::assertCount(3, $client->getCrawler()->filter('#sick-nature option'), 'The carence of 2216 depends on the nature of the leave.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $open = $entityManager->getRepository(Dossier::class)->find($dossier->getId()) ?? throw new \LogicException('The dossier is saved.');
        $client->getContainer()->get(DossierContext::class)->within($open, static fn () => $client->getContainer()->get(PayrollPlanInstaller::class)->installAgreement($open, 'test'));
        $open->moveDate(new \DateTimeImmutable('2026-12-31'), new \DateTimeImmutable('2026-12-24 10:00'));
        $entityManager->flush();
        $crawler = $client->request('GET', $payslip);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('jours d’absence non neutres des douze mois', $this->text($crawler->filter('#payslip-elements')));
        self::assertStringContainsString('bulletins validés des douze mois avant ce mois (0 sur 12)', $this->text($crawler->filter('#payslip-elements')));
        $client->submit($crawler->filter('#payslip-elements')->form());
        self::assertResponseRedirects();
        // 2 730,00 and 7,58 h of break at 17,9996: 2 866,44.
        self::assertStringContainsString('2 866,44', $this->text($client->followRedirect()->filter('main')));
        self::assertStringContainsString('151,67', $this->text($client->getCrawler()->filter('tr[data-code="1000"]')));

        // Under a forfait in days (step 9E.R1a) the base salary shows neither hours nor an hourly rate, and there is no paid break.
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('UPDATE employment_terms SET forfait_days = 216, executive = 1 WHERE employee_id IN (SELECT id FROM employee WHERE dossier_id = ? AND registration_number = ?)', [$dossier->getId(), 'S010']);
        $entityManager->clear();
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $row = $this->text($client->followRedirect()->filter('tr[data-code="1000"]'));
        self::assertStringContainsString('en jours', $row);
        self::assertStringContainsString('2 730,00', $row);
        self::assertStringNotContainsString('151,67', $row);
        self::assertStringNotContainsString('17,99', $row);
    }

    /**
     * Step 9C.2: under 1486 the exit tab proposes the notice at the level's coefficient (an ETAM at 400: two months before two
     * years of seniority, art. 4.2), and the last payslip asks the agreement's own reference salary beside the law's.
     */
    public function testTheEndOfAContractUnder1486(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier);
        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $employee->contract($employee->getContractType(), new \DateTimeImmutable('2025-06-01'), null, null, null, null, null, null);
            $container->get(EntityManagerInterface::class)->flush();
        });
        $exit = $this->url($dossier, '/payroll/employees/S010/exit');
        $form = $client->request('GET', $exit)->filter('#exit-form')->form();
        [$form['reason'], $form['notifiedOn'], $form['exitOn']] = ['personal_dismissal', '2026-02-05', '2026-03-31'];
        $client->submit($form);
        self::assertResponseRedirects();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $client->request('GET', $payslip);
        self::assertSelectorExists('#el-sev-referenceSalary');
        self::assertSelectorNotExists('#el-sev-conventionalReference', '3222 multiplies the reference salary of the law.');

        $this->attachAgreement($client, $dossier, '1486', 'E3.1');
        self::assertStringContainsString('Préavis proposé : 2 mois (conventionnel, convention IDCC 1486 ; la loi prévoit 1 mois)', $this->text($client->request('GET', $exit)->filter('main')));
        $fiche = $this->text($client->request('GET', $this->url($dossier, '/payroll/employees/S010'))->filter('main'));
        self::assertStringContainsString('3 mois à partir du coefficient 275', $fiche);

        // Ten months at the end of March: the law 2 800,00 × 1/4 × 10/12 = 583,33, the agreement 2 600,00 × 1/4 × 10/12 = 541,67.
        $form = $client->request('GET', $payslip)->filter('#payslip-elements')->form();
        [$form['severance[referenceSalary]'], $form['severance[conventionalReference]']] = ['2800', '2600'];
        $client->submit($form);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertSame('2600,00', $crawler->filter('#el-sev-conventionalReference')->attr('value'));
        self::assertStringContainsString('583,33', $this->text($crawler->filter('main')));
        self::assertStringContainsString('541,67', $this->text($crawler->filter('main')));
    }

    /**
     * Step 12.1: the agreement changes from 3222 to 1486. Lucie Perrin keeps N3E2, which the new grid does not know: the
     * establishment names her, the list, her fiche and her payslip say it, and nothing classifies her. Her new level then
     * brings its own text in the classification printed, a text written by hand stays and is said.
     */
    public function testAChangeOfAgreementNamesTheEmployeesToClassifyAgain(): void
    {
        [$client, $dossier] = $this->school();
        $this->attachAgreement($client, $dossier);
        $fiche = $this->url($dossier, '/payroll/employees/S010');
        // The level's own text, as the fiche fills it when left empty.
        $form = ['birthPlace' => 'Montbrison (42)', 'hireTime' => '08:00'];
        $client->submit($client->request('GET', $fiche)->filter('#employee-form')->form($form + ['classification' => '']));
        self::assertSame('Niveau 3, échelon 2 (coefficient 140)', $client->followRedirect()->filter('#classification')->attr('value'));
        self::assertStringNotContainsString('à reclasser', $this->text($client->getCrawler()->filter('main')));

        $establishment = $this->url($dossier, '/payroll/establishment');
        $client->submit($client->request('GET', $establishment)->filter('#payroll-establishment-form')->form(['agreement' => '1486']));
        $crawler = $client->followRedirect();
        self::assertStringContainsString('La convention a changé : un salarié est à reclasser.', $this->text($crawler->filter('body')));
        self::assertStringContainsString('S010 Lucie Perrin (ancien niveau N3E2)', $this->text($crawler->filter('main .px-alert--warning')));
        self::assertStringContainsString('Un salarié à reclasser', $this->text($client->request('GET', $this->url($dossier, '/payroll/employees'))->filter('main')));
        self::assertStringContainsString('gardent le niveau N3E2, absent de la grille de la convention appliquée (IDCC 1486)', $this->text($client->request('GET', $fiche)->filter('main')));

        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $card = $this->text($client->followRedirect()->filter('main'));
        self::assertStringContainsString('Contrôles minimum non contrôlé', $card);
        self::assertStringContainsString('le niveau N3E2 de la fiche n’est pas dans la grille de la convention IDCC 1486', $card);
        self::assertStringNotContainsString('aucun défaut', $card);

        $client->submit($client->request('GET', $fiche)->filter('#employee-form')->form(['agreementLevel' => 'E2.2']));
        $crawler = $client->followRedirect();
        self::assertSame('ETAM position 2.2 (coefficient 310)', $crawler->filter('#classification')->attr('value'), 'The former level’s text does not stay.');
        self::assertStringNotContainsString('à reclasser', $this->text($crawler->filter('main')));
        self::assertStringNotContainsString('à reclasser', $this->text($client->request('GET', $establishment)->filter('main')));
        self::assertStringNotContainsString('non contrôlé', $this->text($client->request('GET', $payslip)->filter('main')));

        $client->submit($client->request('GET', $fiche)->filter('#employee-form')->form(['classification' => 'Assistante comptable']));
        $client->submit($client->followRedirect()->filter('#employee-form')->form(['agreementLevel' => 'E2.3']));
        $crawler = $client->followRedirect();
        self::assertSame('Assistante comptable', $crawler->filter('#classification')->attr('value'));
        self::assertStringContainsString('sa classification imprimée reste « Assistante comptable » : vérifiez-la', $this->text($crawler->filter('body')));
    }

    private function text(\Symfony\Component\DomCrawler\Crawler $node): string
    {
        return (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $node->text());
    }

    private function attachAgreement(KernelBrowser $client, Dossier $dossier, string $idcc = '3222', string $level = 'N3E2'): void
    {
        $container = $client->getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $dossier, $idcc, $level): void {
            $agreement = $container->get(CollectiveAgreementRepository::class)->findOneByIdcc($idcc) ?? throw new \LogicException('Installed by the sync.');
            $container->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier)?->applyAgreement($agreement);
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $terms = $employee->getTerms()[0];
            $terms->describe($terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(), $terms->getBaseSalary(), $level);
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
