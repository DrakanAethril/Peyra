<?php

declare(strict_types=1);

namespace App\Tests\Controller\Payroll;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Payroll\PayrollEstablishment;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DossierKind;
use App\Enum\Payroll\AbsenceMethod;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Dossier\DossierContents;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipEmployment;
use App\Service\Payroll\Payslip\PayslipPrintLines;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Paie et social › Bulletins through HTTP (step 4.4a): ines.morel's dossier on 15/03/2026, the standard
 * plan, Lucie Perrin, comptable at 2 730,00 since 01/01/2026. March lists her payslip « À faire »; a
 * card with an unreadable amount is refused whole; with a seniority bonus of 3 % the payslip is
 * calculated (2 730,00 + 81,90 = 2 811,90 of gross pay) and « Calculé, à valider », and the card keeps
 * what was typed. Step 4.4b: a base forced in the grid, a rubrique removed, one the law makes due refused,
 * the validation that freezes the payslip, its sending, its cancellation, the closing of March - April
 * then reads March in its year to date - and its reopening, a teacher's alone. Inès works at level G,
 * where the tool calculates the payslip (the other levels: PayslipEstablishedScreensTest).
 */
final class PayslipScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testThePayslipOfTheMonth(): void
    {
        [$client, $dossier] = $this->school();

        $client->request('GET', $this->url($dossier, '/payroll/payslips'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Bulletins de mars 2026');
        self::assertSelectorTextContains('main tbody', 'Perrin Lucie');
        self::assertSelectorTextContains('main tbody', 'À faire');

        $crawler = $client->request('GET', $this->url($dossier, '/payroll/payslips/S010'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Bulletin à calculer');
        // The period's head sets « 1er » in superscript, never as escaped text (step 4.9).
        self::assertStringContainsString('du 1<sup>er</sup> au 31 mars 2026 · paiement le', $crawler->filter('.px-card__head small')->eq(1)->html());
        $form = $crawler->filter('#payslip-elements')->form();
        $form['rate[1010]'] = '3';
        $form['amount[1020]'] = 'cent';
        $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Ce nombre n’est pas lisible.');

        $form = $client->getCrawler()->filter('#payslip-elements')->form();
        $form['amount[1020]'] = '';
        $client->submit($form);
        self::assertResponseRedirects($this->url($dossier, '/payroll/payslips/S010'));
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('body', 'Bulletin de Lucie Perrin calculé.');
        self::assertSelectorTextContains('main', 'Calculé, à valider');
        self::assertSame('3', $crawler->filter('#el-rate-1010')->attr('value'));
        $gross = $crawler->filter('tr.px-table__subtotal')->first()->text();
        self::assertStringContainsString('Salaire brut', $gross);
        self::assertSame('281190', preg_replace('/\D/', '', $gross), 'Base 2 730,00 + 3 % = 2 811,90.');
        self::assertStringContainsString('Taux saisi dans les éléments du mois', $crawler->filter('[data-payslip-target="line"] template')->eq(1)->html());

        $client->request('GET', $this->url($dossier, '/payroll/payslips/S999'));
        self::assertResponseStatusCodeSame(404);

        // Step 9D.5b: beside the controls, a dossier that keeps the values noted on an earlier day says so.
        self::assertStringNotContainsString('Ce dossier garde', $crawler->filter('main')->text());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $kept = $em->find(Dossier::class, $dossier->getId());
        self::assertNotNull($kept);
        $kept->notesRegulatoryValuesOf(new \DateTimeImmutable('2026-02-28'));
        $em->flush();
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/payslips/S010'));
        self::assertStringContainsString('Ce dossier garde jusqu’à la fin de 2026 les valeurs réglementaires relevées le 28/02/2026, SMIC compris.', $crawler->filter('main')->text());
    }

    /**
     * The method of the absences (2026-12-08): the list under the days without pay starts on the month's real hours.
     * 7 h of unpaid absence in March 2026 (22 working days, 154 h) come off at 2 730,00 ÷ 154,00 = 17,7273 (124,09), and
     * at 2 730,00 ÷ 151,67 = 17,9996 (126,00) on the monthly hours; the payslip keeps its method and prints it faintly.
     */
    public function testTheMethodOfTheAbsences(): void
    {
        [$client, $dossier] = $this->school();
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/payslips/S010'));
        self::assertSame('real_hours', $crawler->filter('#el-absence-method option[selected]')->attr('value'));
        self::assertCount(0, $crawler->filter('.px-payslip__watermark'), 'Nothing calculated, nothing printed.');

        $form = $crawler->filter('#payslip-elements')->form();
        $form['quantity[1200]'] = '7';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertSame('260591', $this->gross($crawler->filter('tr.px-table__subtotal')->first()->text()), '2 730,00 − 124,09.');
        self::assertSelectorTextContains('.px-payslip__watermark', 'Retenue pour absence calculée sur l’horaire réel du mois');

        $form = $crawler->filter('#payslip-elements')->form();
        $form['absenceMethod'] = 'average_hours';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertSame('260400', $this->gross($crawler->filter('tr.px-table__subtotal')->first()->text()), '2 730,00 − 126,00.');
        self::assertSame('average_hours', $crawler->filter('#el-absence-method option[selected]')->attr('value'));
        self::assertSelectorTextContains('.px-payslip__watermark', 'Retenue pour absence calculée sur l’horaire mensuel moyen');
    }

    public function testAPayslipChangedByHandValidatedAndItsMonthClosed(): void
    {
        [$client, $dossier] = $this->school();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $crawler = $client->request('GET', $payslip);
        $form = $crawler->filter('#payslip-elements')->form();
        $form['rate[1010]'] = '3';
        $client->submit($form);
        $crawler = $client->followRedirect();

        // 140 h at 2 730,00 ÷ 151,67 = 17,9996 → 2 519,94; + 81,90 = 2 601,84, the base marked forced.
        $form = $crawler->filter('#payslip-elements')->form();
        self::assertSame('151,67', $form['cell[1000.base]']->getValue());
        $form['cell[1000.base]'] = '140';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertSame('260184', $this->gross($crawler->filter('tr.px-table__subtotal')->first()->text()));
        self::assertSelectorTextContains('main', 'Modifié, à valider');
        self::assertCount(1, $crawler->filter('input.is-forced[name="cell[1000.base]"]'));

        // Ctrl+Suppr: the seniority bonus goes (2 519,94), the old-age contribution is due and stays.
        $values = $crawler->filter('#payslip-elements')->form()->getPhpValues();
        $client->request('POST', $payslip, $values + ['remove' => '2200']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'La rubrique 2200 · Vieillesse plafonnée est due');
        self::assertSame(['2200'], self::focusedLines($client->getCrawler()), 'Refused, the focus stays on its line.');
        // The focus goes to the line beside the one removed (step 15.2), which the page names.
        $client->request('POST', $payslip, $values + ['remove' => '1010', 'line' => '1000']);
        self::assertResponseRedirects($payslip.'?line=1000');
        $crawler = $client->followRedirect();
        self::assertSame(['1000'], self::focusedLines($crawler));
        self::assertCount(0, $crawler->filter('#payslip-elements [autofocus]'), 'No longer the first element of the month.');
        self::assertSame('251994', $this->gross($crawler->filter('tr.px-table__subtotal')->first()->text()));
        self::assertCount(0, $crawler->filter('tr[data-code="1010"]'));

        // Validated: frozen, then the month's list (nobody else to do); sent; cancelled and validated again.
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects($this->url($dossier, '/payroll/payslips'));
        $crawler = $client->request('GET', $payslip);
        self::assertSelectorTextContains('main', 'Bulletin validé le 15/03/2026');
        self::assertCount(0, $crawler->filter('input[name^="cell["]'));
        $client->request('POST', $payslip, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $payslip.'/send', ['_token' => $crawler->filter('form[action$="/send"] input[name="_token"]')->attr('value')]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('main', 'Envoyé le 15/03/2026');
        self::assertSelectorTextContains('main', 'Duplicata PDF');
        $client->request('GET', $payslip.'/payslip.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $client->getInternalResponse()->getContent());
        $client->request('POST', $payslip.'/cancel', ['_token' => $crawler->filter('form[action$="/cancel"] input[name="_token"]')->attr('value')]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('main', 'Modifié, à valider');
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);

        // March closed: April is paid, and reads March in its year to date (2 519,94 + 2 730,00 = 5 249,94).
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/payslips'));
        self::assertSelectorTextContains('main', 'Tous les bulletins de mars 2026 sont validés');
        $client->request('POST', $this->url($dossier, '/payroll/payslips/close'), ['_token' => $crawler->filter('form[action$="/close"] input[name="_token"]')->attr('value')]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Bulletins d’avril 2026');
        self::assertCount(0, $crawler->filter('form[action$="/reopen"]'), 'A student does not reopen a month.');
        $crawler = $client->request('GET', $payslip);
        $client->submit($crawler->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('part du brut de l’année (5 249,94 €)', str_replace(["\u{202F}", "\u{A0}"], ' ', $crawler->filter('main')->text()));
        $client->request('POST', $this->url($dossier, '/payroll/payslips/reopen'), ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);

        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/payslips'));
        $client->request('POST', $this->url($dossier, '/payroll/payslips/reopen'), ['_token' => $crawler->filter('form[action$="/reopen"] input[name="_token"]')->attr('value')]);
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Bulletins de mars 2026');
        self::assertSelectorTextContains('main tbody', 'Validé');
    }

    /** The base of the withholding tax typed by hand (review 15.R): the foot of the payslip gives it, on screen and on paper, like its line. */
    public function testTheFootOfThePayslipGivesTheBaseTyped(): void
    {
        [$client, $dossier] = $this->school();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $foot = static fn (Crawler $crawler): string => str_replace(["\u{a0}", "\u{202f}"], ' ', $crawler->filter('.px-kpi')->eq(2)->text());
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('% du net imposable', $foot($crawler));
        $form = $crawler->filter('#payslip-elements')->form();
        $calculated = $form['cell[4200.base]']->getValue();
        \assert(\is_string($calculated));
        $form['cell[4200.base]'] = $calculated;
        $client->submit($form);
        self::assertStringContainsString('% du net imposable', $foot($client->followRedirect()), 'Typed to the calculation, it changes nothing.');
        $form['cell[4200.base]'] = '2000';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('de 2 000,00, base saisie à la main', $foot($crawler));

        $container = $client->getContainer();
        $paper = $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): string {
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $month = new \DateTimeImmutable('2026-03-01');
            $monthly = $container->get(PayslipBook::class)->payslipOf($employee, $month) ?? throw new \LogicException('The payslip is there.');
            $result = $container->get(PayslipBook::class)->resultOf($monthly)['payslip'] ?? throw new \LogicException('It calculates.');

            return $container->get('twig')->render('payroll/payslip.pdf.html.twig', ['pdf' => true, 'dossier' => $dossier, 'company' => $dossier->getCompany(), 'employee' => $employee, 'employment' => PayslipEmployment::of($monthly), 'nir' => null, 'month' => $month, 'pay_day' => $dossier->getDossierDate(), 'payslip' => $monthly, 'result' => $result, 'lines' => PayslipPrintLines::of($result), 'duplicate' => false, 'absence_method' => AbsenceMethod::RealHours, 'agreement' => null, 'forfait' => null]);
        });
        self::assertStringContainsString('base 2 000,00 saisie à la main · taux', str_replace(["\u{a0}", "\u{202f}"], ' ', html_entity_decode($paper)));
    }

    /**
     * Step 12.2: the header of a validated payslip keeps the job, the status and the classification of its validation when
     * the fiche is corrected afterwards. A payslip validated before that step froze none of them: it still reads the fiche.
     */
    /** @return list<?string> the lines of the payslip that take the focus when the page opens, or hold the cell that does */
    private static function focusedLines(Crawler $page): array
    {
        return $page->filter('tr[data-code]')->reduce(static fn (Crawler $line): bool => null !== $line->attr('autofocus') || $line->filter('[autofocus]')->count() > 0)->each(static fn (Crawler $line): ?string => $line->attr('data-code'));
    }

    public function testTheHeaderOfAValidatedPayslipIsFrozen(): void
    {
        [$client, $dossier] = $this->school();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $container = $client->getContainer();
        $counted = static function () use ($container, $dossier): array {
            $contents = $container->get(DossierContents::class)->of($dossier);

            return [$contents['validatedPayslips'], $contents['payslipsToValidate']];
        };
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        self::assertSame([0, 1], $counted(), 'What a restore point counts of the payslips.');
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        self::assertSame([1, 0], $counted());

        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $lucie = $container->get(EmployeeRepository::class)->findOneBy(['dossier' => $dossier, 'registrationNumber' => 'S010']);
            \assert($lucie instanceof Employee);
            $march = new \DateTimeImmutable('2026-03-01');
            $terms = $lucie->termsAt(PayslipBook::payDay($march));
            $terms->describe('Chef comptable', 'Niveau 7', true, $terms->getWorkingTime(), $terms->getMonthlyHours(), $terms->getBaseSalary());

            $validated = $container->get(PayslipBook::class)->payslipOf($lucie, $march);
            \assert($validated instanceof MonthlyPayslip);
            self::assertEquals(new PayslipEmployment('Comptable', 'Non-cadre', ''), PayslipEmployment::of($validated));

            $older = $validated->getFrozen();
            \assert(\is_array($older));
            unset($older['employment']);
            new \ReflectionProperty(MonthlyPayslip::class, 'frozen')->setValue($validated, $older);
            self::assertEquals(new PayslipEmployment('Chef comptable', 'Cadre', 'Niveau 7'), PayslipEmployment::of($validated));
        });
        $client->request('GET', $payslip.'/payslip.pdf');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    /**
     * Review 12.R: what the screen says of the contract beside a validated payslip - monthly hours, base salary, withholding
     * rate - is what the payslip was calculated on, not the fiche corrected since; a payslip to calculate reads the fiche.
     */
    public function testTheContractBesideAValidatedPayslipIsTheOneItWasCalculatedOn(): void
    {
        [$client, $dossier] = $this->school();
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        $rows = static fn (): array => \array_slice($client->request('GET', $payslip)->filter('.px-payslip__elements tr')->each(static fn (Crawler $row): string => preg_replace('/\s+/u', ' ', $row->text()) ?? ''), 0, 3);
        $before = $rows();
        self::assertStringContainsString('151,67', $before[0]);
        self::assertStringContainsString('2 730,00', $before[1]);

        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $lucie = $container->get(EmployeeRepository::class)->findOneBy(['dossier' => $dossier, 'registrationNumber' => 'S010']);
            \assert($lucie instanceof Employee);
            $terms = $lucie->termsAt(PayslipBook::payDay(new \DateTimeImmutable('2026-03-01')));
            $terms->describe($terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), '160.33', Money::euros('3100.00'));
            new \ReflectionProperty(Employee::class, 'withholdingRate')->setValue($lucie, '9.9');
            $container->get(EntityManagerInterface::class)->flush();
        });
        self::assertSame($before, $rows());
    }

    /**
     * Level B (review 4.7): the student enters the elements of the month and the tool calculates; the
     * « Contrôles » card says what it checked, and a value typed in the payslip that differs from the
     * calculation is a fault that stops the validation - said, never corrected.
     */
    public function testAPayslipCalculatedAndControlledAtLevelB(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::Blocking);
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $crawler = $client->request('GET', $payslip);
        $form = $crawler->filter('#payslip-elements')->form();
        $form['rate[1010]'] = '3';
        $client->submit($form);
        $crawler = $client->followRedirect();

        self::assertSelectorTextNotContains('main', 'Bulletin à établir');
        self::assertSame('151,67', $crawler->filter('#payslip-elements')->form()['cell[1000.base]']->getValue(), 'The calculation is shown.');
        self::assertCount(4, $crawler->filter('.px-kpi'));
        // 2 730,00 ÷ 151,67 = 17,9996 € an hour, above the SMIC of March 2026 (12,02 €).
        self::assertSelectorTextContains('main', 'Salaire horaire de 17,9996 € au moins égal au SMIC (12,02 €)');
        self::assertSelectorTextContains('main', 'Contrôles aucun défaut');

        $form = $crawler->filter('#payslip-elements')->form();
        $form['cell[1000.employeeRate]'] = '18';
        $client->submit($form);
        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('input.is-gap[name="cell[1000.employeeRate]"]'));
        self::assertSelectorTextContains('main', 'Contrôles un défaut, bloquant');
        self::assertSelectorTextContains('main', 'Une valeur saisie dans le bulletin diffère du calcul de l’outil');

        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('main', 'Un contrôle du bulletin est en défaut : revoyez-le avant de valider.');

        // Emptied, the cell goes back to the calculation: the payslip validates.
        $form = $crawler->filter('#payslip-elements')->form();
        $form['cell[1000.employeeRate]'] = '';
        $client->submit($form);
        $crawler = $client->followRedirect();
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Validé');
    }

    /** Level 0 (step 4.4c): the payslip starts with no line, and the student adds and removes any rubrique. */
    public function testAnEmptyPayslipAtLevelZero(): void
    {
        [$client, $dossier] = $this->school(AssistanceLevel::None);
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $client->submit($client->request('GET', $payslip)->filter('#payslip-elements')->form());
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-code]'));

        $values = $crawler->filter('#payslip-elements')->form()->getPhpValues();
        $client->request('POST', $payslip, $values + ['add' => '1000']);
        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('tr[data-code="1000"]'));
        self::assertSame('', $crawler->filter('#payslip-elements')->form()['cell[1000.base]']->getValue());
        $client->request('POST', $payslip, $crawler->filter('#payslip-elements')->form()->getPhpValues() + ['remove' => '1000']);
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-code]'), 'At level 0 even a due rubrique is removed.');
    }

    /** Step 4.4c: the last payslip's card, the receipt it gives once validated, and what it keeps from moving on the fiche. */
    public function testTheLastPayslipAndItsReceipt(): void
    {
        [$client, $dossier] = $this->school();
        $container = $client->getContainer();
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $lucie = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('Lucie');
            $draft = new ExitDraft();
            [$draft->reason, $draft->notifiedOn, $draft->exitOn] = ['resignation', '2026-02-27', '2026-03-31'];
            $exits = $container->get(EmployeeExits::class);
            $exits->record($lucie, $exits->check($draft, $lucie) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $container->get(EntityManagerInterface::class)->flush();
        });
        $payslip = $this->url($dossier, '/payroll/payslips/S010');
        $crawler = $client->request('GET', $payslip);
        self::assertSelectorTextContains('main', 'Dernier bulletin du contrat');
        $form = $crawler->filter('#payslip-elements')->form();
        [$form['compensatoryLeave[hours]'], $form['compensatoryLeave[daysTaken]'], $form['compensatoryLeave[daysAcquired]'], $form['compensatoryLeave[referenceGross]']] = ['35', '5', '25', '27300'];
        $client->submit($form);
        $crawler = $client->followRedirect();
        // Kept: 35 h × 17,9996 = 629,99; tenth: (27 300,00 + 2 730,00) × 5 ÷ 25 = 6 006,00 × 10 % = 600,60. The better: 629,99.
        self::assertStringContainsString('629,99', $crawler->filter('tr[data-code="1320"]')->text());

        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/final-settlement.pdf'));
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $payslip.'/validate', ['_token' => $crawler->filter('form[action$="/validate"] input[name="_token"]')->attr('value')]);
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/employees/S010/exit'));
        self::assertSelectorTextContains('main', 'Générer le reçu pour solde de tout compte');
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/final-settlement.pdf'));
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        // The exit the payslip read no longer moves; the employee is not deleted.
        $client->request('POST', $this->url($dossier, '/payroll/employees/S010/exit/cancel'), ['_token' => $crawler->filter('#exit-cancel input[name="_token"]')->attr('value')]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Le bulletin de mars 2026 est validé');
        $crawler = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'));
        $client->request('POST', $this->url($dossier, '/payroll/employees/S010/delete'), ['_token' => $crawler->filter('#employee-delete input[name="_token"]')->attr('value')]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Ce salarié a des bulletins validés');

        // The fiche's tabs read it.
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/payslips'));
        self::assertSelectorTextContains('main tbody', 'Mars 2026');
        self::assertSelectorTextContains('main tbody', 'Validé');
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/payslips/2026-03.pdf'));
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/year-to-date'));
        self::assertSelectorTextContains('main', 'Cumuls de l’année après mars 2026');
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/absences'));
        self::assertSelectorTextContains('main', 'Aucune absence en 2026.');
    }

    private function gross(string $text): string
    {
        return (string) preg_replace('/\D/', '', $text);
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier */
    private function school(AssistanceLevel $level = AssistanceLevel::Guided): array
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
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $entityManager->persist(new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67'));
            $entityManager->flush();
            $container->get(PayrollPlanInstaller::class)->installStandard($dossier, 'test');
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S010', 'Perrin', 'Lucie', 'F', '1994-06-12'];
            [$draft->contractType, $draft->hiredOn] = ['permanent', '2021-09-01'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime] = ['Assistante administrative', '', 'non_executive', 'full_time'];
            $draft->baseSalary = 210_000;
            $lucie = $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
            $draft = EmployeeDraft::of($lucie, $lucie->termsAt(new \DateTimeImmutable('2021-09-01')));
            [$draft->termsFrom, $draft->jobTitle, $draft->baseSalary] = ['2026-01-01', 'Comptable', 273_000];
            $sheet->update($lucie, $sheet->check($draft, $dossier, $lucie) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
        });

        return [$client, $dossier];
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
