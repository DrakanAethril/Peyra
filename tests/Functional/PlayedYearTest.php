<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Enum\Identity\EnrolmentOrigin;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Identity\UserRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The year of step 7.7, replayed from an empty Peyra on the demonstration dossier: the rentrée through
 * the administrator's screens, the students placed by their first sign-in, Menuiserie Vasseur handed
 * out to the first-year class through « Distribuer » (sent twice, one distribution), the missions of
 * every lot that has some given and played (`app:dev:dossiers`: the pièces of April, the year's VAT and
 * inventory, SQL and costs), the follow-up, the correction positioned and published then read by the
 * student, the exercise 2026 closed by a second-year student, the next year and the passage de classe.
 * Each step goes through the door a teacher or a student uses; what is checked is what they would read.
 */
final class PlayedYearTest extends WebTestCase
{
    use SignsIn;

    private const string FIRST = 'BTS CG 1';
    private const string SECOND = 'BTS CG 2';

    public function testAYearFromTheRentreeToThePassageDeClasse(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $container = $client->getContainer();
        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-09-01 08:00'));
        $container->get(DemoInstaller::class)->installTemplate('test', new \DateTimeImmutable('2026-09-01 08:00'));

        // The rentrée: the year, its two classes, the directory's groups, the teachers of each class.
        $this->submitLogin($client, 'prof.durand');
        $this->as($client, 'prof.martin');
        $this->createYear($client, '2026-09-01', '2027-08-31', false);
        self::assertSelectorTextContains('.px-statusbar', 'Année 2026-2027 créée ; c’est l’année courante.');
        $this->createClass($client, self::FIRST, '1');
        $this->createClass($client, self::SECOND, '2');
        [$cg1, $cg2] = $this->classes($client, '2026-2027');
        $crawler = $client->request('GET', '/teacher/admin/directory');
        $client->submit($crawler->filter('#directory-form')->form(['group[cg-1]' => (string) $cg1->getId(), 'group[cg-2]' => (string) $cg2->getId()]));
        self::assertResponseRedirects();
        foreach ([[$cg1, 'prof.durand'], [$cg2, 'prof.martin']] as [$class, $teacher]) {
            $page = '/teacher/admin/classes/'.$class->getId();
            $crawler = $client->request('GET', $page);
            $client->submit($crawler->filter('form[action="'.$page.'/teachers"]')->form(['teacher' => (string) $this->account($client, $teacher)?->getId()]));
            self::assertResponseRedirects();
        }

        // First sign-ins: each student is placed by their group.
        $first = ['lucas.bernard', 'manon.chevalier', 'theo.garnier'];
        $second = ['yasmine.haddad', 'louis.perret'];
        foreach ([...$first, ...$second] as $login) {
            $this->as($client, $login);
        }
        self::assertSame($cg1->getId(), $this->enrolment($client, 'lucas.bernard', '2026-2027')?->getSchoolClass()->getId());
        self::assertSame($cg2->getId(), $this->enrolment($client, 'louis.perret', '2026-2027')?->getSchoolClass()->getId());

        // « Distribuer » Menuiserie Vasseur to the first year, sent twice: one distribution, a dossier each.
        $this->as($client, 'prof.durand');
        $template = $container->get(DemoInstaller::class)->findTemplate() ?? throw new \LogicException('Installed.');
        $base = '/teacher/library/'.$template->getId().'/distribute';
        $crawler = $client->request('GET', $base.'?class='.$cg1->getId());
        $picked = $crawler->filter('input[name="pick[]"]')->each(static fn (Crawler $box): string => (string) $box->attr('value'));
        $crawler = $client->request('GET', $base.'/summary?'.http_build_query(['class' => $cg1->getId(), 'step' => 1, 'mode' => 'individual', 'pick' => $picked]));
        self::assertSelectorTextContains('main', '3 dossiers seront créés');
        $form = $crawler->filter('form[action="'.$base.'"]')->form();
        $client->submit($form);
        $client->submit($form);
        self::assertResponseRedirects();
        self::assertCount(1, $container->get(DistributionRepository::class)->findBy(['schoolClass' => $cg1]));
        $client->followRedirect();
        self::assertSelectorTextContains('main', 'Distribution terminée · 3 dossiers prêts sur 3');

        // The missions of the lots, given and played as in development: April's pièces to the first year,
        // the year's template with its VAT and inventory missions, SQL and costs to the second year.
        $tester = new CommandTester(new Application($client->getKernel())->find('app:dev:dossiers'));
        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay();
        foreach (['Avril, de la pièce à l’écriture', 'Requêtes SQL sur le dossier', 'Coût de revient et seuil de rentabilité', 'TVA du mois', 'Travaux d’inventaire et clôture'] as $mission) {
            self::assertStringContainsString('Mission « '.$mission.' » donnée', $display);
        }

        // The follow-up of April's mission: who handed in, where the class stumbles.
        $assignment = null;
        foreach ($container->get(MissionAssignmentRepository::class)->findAll() as $candidate) {
            // « Avril sur Sage » (step 8.9), given to a second distribution of the class, is not in the year played.
            if ($candidate->getDistribution()->getSchoolClass()->getId() === $cg1->getId() && 'individual' === $candidate->getDistribution()->getMode()->value && 'Avril, de la pièce à l’écriture' === $candidate->getMission()->getTitle()) {
                $assignment = $candidate;
            }
        }
        self::assertNotNull($assignment);
        $client->request('GET', '/teacher/missions/'.$assignment->getId().'/follow');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Missions rendues');
        self::assertSelectorTextContains('main', 'Où la classe bute');

        // The correction: every copy positioned as proposed, then published; the student reads it.
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction');
        $copies = array_values(array_unique($crawler->filter('main a[href*="/correction/"]')->each(static fn (Crawler $link): string => (string) $link->attr('href'))));
        self::assertCount(3, $copies);
        foreach ($copies as $copy) {
            $page = $client->request('GET', $copy);
            $client->submit($page->filter('form[action="'.$copy.'"]')->form());
            self::assertResponseRedirects();
        }
        $crawler = $client->request('GET', '/teacher/missions/'.$assignment->getId().'/correction');
        self::assertSelectorTextContains('main', '3 copies positionnées sur 3');
        $client->submit($crawler->filter('form[action$="/publish"]')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', 'Correction publiée');
        $this->as($client, 'lucas.bernard');
        // His copy of the mission's distribution: since step 9B.8 he also holds the other case's dossier.
        $copy = $container->get(DistributionCopyRepository::class)->findOneBy(['distribution' => $assignment->getDistribution()->getId(), 'student' => $this->account($client, 'lucas.bernard')?->getId()]);
        $client->request('GET', '/d/'.$copy?->getDossier()?->getId().'/mission/'.$assignment->getId().'/correction');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Positionnement');

        // A second-year student closes the exercise 2026 of the year's dossier: 2027 opens on its à-nouveaux. The
        // copy of the E5 mock exam comes from the same template and is not that dossier (step 6.5a).
        $this->as($client, 'louis.perret');
        $yearTemplate = $container->get(DemoInstaller::class)->findYearTemplate() ?? throw new \LogicException('Installed.');
        $year = null;
        foreach ($container->get(DossierRepository::class)->findForStudent($this->account($client, 'louis.perret') ?? throw new \LogicException('Signed in.')) as $dossier) {
            if ($dossier->getSourceTemplate()?->getId() === $yearTemplate->getId() && [] === $container->get(ExamCandidateRepository::class)->findByDossierIds([(int) $dossier->getId()])) {
                $year ??= $dossier;
            }
        }
        self::assertNotNull($year);
        $crawler = $client->request('GET', '/d/'.$year->getId().'/closing/exercise');
        self::assertSelectorTextContains('h1', 'Clôture de l’exercice 2026');
        $client->submit($crawler->filter('form[action$="/closing/exercise/close"]')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('.px-statusbar', 'Exercice 2026 clos');
        self::assertSelectorTextContains('.px-statusbar', 'à-nouveaux AN-2027-00001 de l’exercice 2027 générés.');

        // The next year takes over the classes; it becomes current; the first year passes into the second.
        $held = \count($container->get(DossierRepository::class)->findForStudent($this->account($client, 'lucas.bernard') ?? throw new \LogicException('Signed in.')));
        $this->as($client, 'prof.martin');
        $this->createYear($client, '2027-09-01', '2028-08-31', true);
        $next = $this->year($client, '2027-2028');
        $crawler = $client->request('GET', '/teacher/admin/years');
        $client->submit($crawler->filter('form[action="/teacher/admin/years/'.$next->getId().'/current"]')->form());
        [, $nextCg2] = $this->classes($client, '2027-2028');
        $crawler = $client->request('GET', '/teacher/classes/promotion/'.$cg1->getId());
        self::assertCount(3, $crawler->filter('input[name="pass[]"][checked]'));
        $crawler = $client->submit($crawler->filter('#promotion-form')->form());
        self::assertSelectorTextContains('.px-card', '3 passent en BTS CG 2 · 2027-2028. Les dossiers ne sont pas touchés.');
        $client->submit($crawler->filter('form[action$="/promotion/'.$cg1->getId().'"]')->form());
        self::assertResponseRedirects('/teacher/classes/'.$nextCg2->getId());
        foreach ($first as $login) {
            $enrolment = $this->enrolment($client, $login, '2027-2028');
            self::assertSame([$nextCg2->getId(), EnrolmentOrigin::Promotion], [$enrolment?->getSchoolClass()->getId(), $enrolment?->getOrigin()], $login);
        }
        // The dossiers of the year stay their students'.
        self::assertCount($held, $container->get(DossierRepository::class)->findForStudent($this->account($client, 'lucas.bernard') ?? throw new \LogicException('Signed in.')));
    }

    private function as(KernelBrowser $client, string $login): void
    {
        $this->signOut($client);
        $this->submitLogin($client, $login);
    }

    private function createYear(KernelBrowser $client, string $start, string $end, bool $takeOver): void
    {
        $crawler = $client->request('GET', '/teacher/admin/years');
        $form = $crawler->filter('form[action="/teacher/admin/years"]')->form(['starts_on' => $start, 'ends_on' => $end]);
        if (isset($form['take_over'])) {
            $box = $form['take_over'];
            \assert($box instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
            $takeOver ? $box->tick() : $box->untick();
        }
        $client->submit($form);
        self::assertResponseRedirects('/teacher/admin/years');
        $client->followRedirect();
    }

    private function createClass(KernelBrowser $client, string $name, string $level): void
    {
        $crawler = $client->request('GET', '/teacher/admin/classes');
        $client->submit($crawler->filter('form[action="/teacher/admin/classes"][method="post"]')->form(['name' => $name, 'level' => $level]));
        self::assertResponseRedirects();
    }

    /** @return list<SchoolClass> the year's classes, first year first */
    private function classes(KernelBrowser $client, string $year): array
    {
        return $client->getContainer()->get(SchoolClassRepository::class)->findByYear($this->year($client, $year));
    }

    private function year(KernelBrowser $client, string $label): SchoolYear
    {
        $client->getContainer()->get(EntityManagerInterface::class)->clear();
        foreach ($client->getContainer()->get(SchoolYearRepository::class)->findAllNewestFirst() as $year) {
            if ($year->getLabel() === $label) {
                return $year;
            }
        }

        throw new \LogicException('No year '.$label);
    }

    private function enrolment(KernelBrowser $client, string $login, string $year): ?\App\Entity\Identity\Enrolment
    {
        $student = $client->getContainer()->get(UserRepository::class)->findOneBy(['login' => $login]) ?? throw new \LogicException('No account '.$login);

        return $client->getContainer()->get(EnrolmentRepository::class)->findOneForStudentAndYear($student, $this->year($client, $year));
    }
}
