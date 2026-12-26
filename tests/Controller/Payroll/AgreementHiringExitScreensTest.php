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
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\PayrollEstablishmentRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Identity\SchoolClasses;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Environment;

/**
 * The trial period and the notice of IDCC 3222 on the screens (step 9A.10): ines.morel's dossier on 15/03/2026 under
 * the agreement, Lucie Perrin (S010) at level N3E2 (ouvriers et employés), a CDI since 01/09/2021. The fiche says the
 * periods of the categories and refuses a longer one (3 months against 2); the contract names the agreement, the
 * level and the renewal; the exit tab proposes the agreement's notice with its origin (a resignation: 1 month, the
 * agreement's alone; a dismissal after 4 years: 2 months, the law's, the agreement's being the same).
 */
final class AgreementHiringExitScreensTest extends WebTestCase
{
    use BuildsSchool;
    use SavesDossiers;
    use SignsIn;

    public function testTheFicheProposesTheTrialPeriodsAndRefusesALongerOne(): void
    {
        [$client, $dossier] = $this->school();

        $crawler = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'));
        self::assertResponseIsSuccessful();
        $hint = (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $crawler->filter('main')->text());
        self::assertStringContainsString('Convention (IDCC 3222) : Ouvriers et employés : 2 mois, renouvelable une fois (1 mois au plus)', $hint);
        self::assertStringContainsString('Cadres : 4 mois', $hint);

        $client->getContainer()->get(DossierContext::class)->within($dossier, function () use ($client, $dossier): void {
            $container = $client->getContainer();
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $sheet = $container->get(EmployeeSheet::class);
            $draft = EmployeeDraft::of($employee, $employee->termsAt(new \DateTimeImmutable('2026-03-15')));
            $draft->trialPeriod = '3 mois';
            self::assertNull($sheet->check($draft, $dossier, $employee));
            self::assertSame('La convention limite l’essai des ouvriers et employés à 2 mois, renouvelable une fois (1 mois au plus) ; cette durée le dépasse.', $draft->errors['trialPeriod']);
            $draft->trialPeriod = '2 mois';
            self::assertNotNull($sheet->check($draft, $dossier, $employee));
        });
    }

    /**
     * The fiche as the mission's assistance level says (step 9A.12; conception § 16.5): article 14 limits an ouvrier's
     * trial to 2 months. « Contrôles bloquants » refuses 3 months; « Avertissements » saves them and says so on the
     * fiche; « Aucun filet » saves them without a word.
     */
    public function testATooLongTrialFollowsTheAssistanceLevel(): void
    {
        [$client, $dossier] = $this->school();
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);
        $limit = 'La convention limite l’essai des ouvriers et employés à 2 mois, renouvelable une fois (1 mois au plus) ; cette durée le dépasse.';

        $this->level($client, $ines, AssistanceLevel::Blocking);
        $form = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'))->filter('#employee-form')->form();
        $form['trialPeriod'] = '3 mois';
        [$form['birthPlace'], $form['hireTime']] = ['Montbrison (42)', '08:00'];
        $crawler = $client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($limit, $crawler->filter('main')->text());

        $this->level($client, $ines, AssistanceLevel::Warnings);
        $form = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'))->filter('#employee-form')->form();
        $form['trialPeriod'] = '3 mois';
        $client->submit($form);
        self::assertResponseRedirects();
        $text = $client->followRedirect()->filter('main')->text();
        self::assertStringContainsString('Période d’essai : '.$limit, $text);

        $this->level($client, $ines, AssistanceLevel::None);
        $text = $client->request('GET', $this->url($dossier, '/payroll/employees/S010'))->filter('main')->text();
        self::assertStringNotContainsString('Période d’essai : '.$limit, $text, 'Aucun filet : rien n’est signalé.');
    }

    public function testTheContractNamesTheAgreementTheLevelAndTheRenewal(): void
    {
        [$client, $dossier] = $this->school();
        $client->request('GET', $this->url($dossier, '/payroll/employees/S010/contract.pdf'));
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');

        $container = $client->getContainer();
        $html = $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): string {
            $employee = $container->get(EmployeeRepository::class)->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('S010');
            $agreement = $container->get(PayrollEstablishmentRepository::class)->findOfDossier($dossier)?->getAgreement() ?? throw new \LogicException('Attached.');
            $employee->contract($employee->getContractType(), $employee->getHiredOn(), null, '2 mois', null, null, null, null);
            $terms = $employee->getTerms()[0];

            return $container->get(Environment::class)->render('payroll/hiring/contract.pdf.html.twig', [
                'pdf' => true, 'dossier' => $dossier, 'company' => $dossier->getCompany(), 'employee' => $employee, 'nir' => null, 'terms' => $terms,
                'collective_hours' => '151.67', 'bodies' => [], 'agreement' => $agreement, 'agreement_level' => $agreement->getLevel('N3E2'),
                'agreement_category' => $agreement->getCategories()[0], 'trial_renewal_months' => 1, 'modality' => null,
                'overtime' => null, 'pay' => PayslipEmployee::at($employee, $terms->getEffectiveFrom()),
            ]);
        });
        $text = (string) preg_replace('/\s+/u', ' ', strip_tags($html));
        // Each name of the catalogue inside its sentence, no word twice (15.R).
        self::assertStringContainsString('relève de la convention collective nationale des menuiseries, charpentes et constructions industrialisées et portes planes (IDCC 3222) : le salarié est classé au niveau 3, échelon 2, catégorie ouvriers et employés.', $text);
        self::assertStringContainsString('Cette période est renouvelable une fois, d’un commun accord, pour une durée au plus égale à 1 mois', $text);
        self::assertStringNotContainsString('Aucune convention collective n’est appliquée', $text);
    }

    public function testTheExitTabProposesTheAgreementsNoticeWithItsOrigin(): void
    {
        [$client, $dossier] = $this->school();

        $crawler = $client->request('GET', $this->url($dossier, '/payroll/employees/S010/exit'));
        $form = $crawler->filter('#exit-form')->form();
        [$form['reason'], $form['notifiedOn'], $form['exitOn']] = ['resignation', '2026-01-15', '2026-02-15'];
        $client->submit($form);
        $client->followRedirect();
        $text = (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $client->getCrawler()->filter('main')->text());
        self::assertStringContainsString('Préavis proposé : 1 mois (conventionnel, convention IDCC 3222 ; la loi ne fixe rien)', $text);

        $form = $client->getCrawler()->filter('#exit-form')->form();
        $form['reason'] = 'personal_dismissal';
        $form['exitOn'] = '2026-03-14';
        $client->submit($form);
        $client->followRedirect();
        $text = (string) preg_replace('/[\s\x{a0}\x{202f}]+/u', ' ', $client->getCrawler()->filter('main')->text());
        self::assertStringContainsString('Préavis proposé : 2 mois (légal, le plus long des deux, convention IDCC 3222 ; la convention prévoit 2 mois)', $text);
    }

    /** Step 12.1: an exit before the end of its notice is recorded at every level, said as a fault (G, B), as a warning (A), not at all (0). */
    public function testANoticeCutShortFollowsTheAssistanceLevel(): void
    {
        [$client, $dossier] = $this->school();
        $ines = $this->account($client, 'ines.morel');
        \assert($ines instanceof User);
        $url = $this->url($dossier, '/payroll/employees/S010/exit');
        $form = $client->request('GET', $url)->filter('#exit-form')->form();
        [$form['reason'], $form['notifiedOn'], $form['exitOn']] = ['resignation', '2026-01-15', '2026-01-31'];
        $client->submit($form);
        self::assertResponseRedirects($url);

        $said = 'Préavis trop court Un préavis de 1 mois notifié le 15/01/2026 court jusqu’au 14/02/2026';
        foreach ([[AssistanceLevel::Guided, 'danger'], [AssistanceLevel::Blocking, 'danger'], [AssistanceLevel::Warnings, 'warning'], [AssistanceLevel::None, null]] as [$level, $tone]) {
            $this->level($client, $ines, $level);
            $main = $client->request('GET', $url)->filter('main');
            $alerts = $main->filter(null === $tone ? '.px-alert' : '.px-alert--'.$tone)->each(static fn ($alert): string => (string) preg_replace('/\s+/u', ' ', $alert->text()));
            self::assertSame(null !== $tone, str_contains(implode(' ', $alerts), $said), $level->value);
        }

        $form = $client->getCrawler()->filter('#exit-form')->form();
        $form['exitOn'] = '2026-02-14';
        $client->submit($form);
        $this->level($client, $ines, AssistanceLevel::Blocking);
        self::assertStringNotContainsString('Préavis trop court', $client->request('GET', $url)->filter('main')->text());
    }

    /** @return array{KernelBrowser, Dossier} the client signed in as ines.morel, her dossier under IDCC 3222 with Lucie Perrin (S010, N3E2) */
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
        $dossier = $this->savedDossier(DossierKind::Student, $ines, $year);
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): void {
            $entityManager = $container->get(EntityManagerInterface::class);
            $establishment = new PayrollEstablishment($dossier, '8.69', '2.1', null, '151.67');
            $establishment->applyAgreement($container->get(CollectiveAgreementRepository::class)->findOneByIdcc('3222') ?? throw new \LogicException('Installed by the sync.'));
            $entityManager->persist($establishment);
            $entityManager->flush();
            $sheet = $container->get(EmployeeSheet::class);
            $draft = new EmployeeDraft();
            [$draft->registrationNumber, $draft->lastName, $draft->firstName, $draft->sex, $draft->birthDate] = ['S010', 'Perrin', 'Lucie', 'F', '1994-06-12'];
            [$draft->contractType, $draft->hiredOn, $draft->agreementLevel] = ['permanent', '2021-09-01', 'N3E2'];
            [$draft->jobTitle, $draft->classification, $draft->status, $draft->workingTime] = ['Comptable', '', 'non_executive', 'full_time'];
            $draft->baseSalary = 273_000;
            $sheet->create($dossier, $sheet->check($draft, $dossier) ?? throw new \LogicException(implode(' ', $draft->errors)), 'test');
            $entityManager->flush();
        });

        return [$client, $dossier];
    }

    private function level(KernelBrowser $client, User $user, AssistanceLevel $level): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(User::class, $user->getId()) ?? throw new \LogicException('The student.'))->setAssistanceLevel($level);
        $entityManager->flush();
    }

    private function url(Dossier $dossier, string $path): string
    {
        return '/d/'.$dossier->getId().$path;
    }
}
