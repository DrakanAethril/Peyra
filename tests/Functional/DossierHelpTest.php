<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Identity\SchoolClasses;
use App\Tests\Support\PreparesExam;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The « ? » inside a dossier (step 11.1): the teachers' help, for a teacher alone. In a template as in a
 * student's copy it opens the article of the screen, in a tab of its own; the student, the candidate of
 * an exam and the teacher signed in as a student read a screen with no way to the help.
 */
final class DossierHelpTest extends WebTestCase
{
    use PreparesExam;

    private const string MARK = '.px-topbar a[aria-label="Aide de cet écran"]';

    /** A screen of a dossier => its article, null for the contents page. */
    private const array SCREENS = [
        '' => null,
        '/documents' => 'processus-p1',
        '/accounting/entry' => 'saisir-valider-corriger',
        '/accounting/brouillard' => 'saisir-valider-corriger',
        '/accounting/lettering' => 'banque-et-lettrage',
        '/closing/exercise' => 'processus-p2',
        '/tax/vat' => 'tva-debits-encaissements-etranger',
        '/payroll/employees' => 'processus-p4',
        '/payroll/payslips' => 'la-paie-d-un-mois',
        '/payroll/entries' => 'la-paie-d-un-mois',
        '/payroll/establishment' => 'conventions-collectives',
        '/costs' => 'processus-p5',
        '/financial-analysis' => 'processus-p6',
        '/controls' => 'processus-p7',
        '/restore-points' => 'points-de-restauration',
    ];

    public function testATeacherHasTheArticleOfTheScreenInATemplateAndInAStudentsCopy(): void
    {
        [$client, , $copy] = $this->classroom();
        $durand = $this->account($client, 'prof.durand');
        $template = $this->savedDossier(DossierKind::Template, $durand);

        foreach ([$template, $copy] as $dossier) {
            foreach (self::SCREENS as $screen => $slug) {
                $crawler = $client->request('GET', '/d/'.$dossier->getId().$screen);
                self::assertResponseIsSuccessful($screen);
                $mark = $crawler->filter(self::MARK);
                self::assertCount(1, $mark, $screen);
                self::assertSame('/teacher/help'.(null === $slug ? '' : '/'.$slug), $mark->attr('href'), $screen);
                self::assertSame('_blank', $mark->attr('target'), $screen);
                self::assertSame('noopener', $mark->attr('rel'), $screen);
            }
        }
        $client->click($mark->link());
        self::assertResponseIsSuccessful();
        // In her own space the « ? » still opens in the same tab.
        self::assertNull($client->request('GET', '/teacher/classes')->filter(self::MARK)->attr('target'));
    }

    public function testAStudentHasNoWayToTheHelpInTheirDossier(): void
    {
        [$client, , $copy] = $this->classroom();
        $this->examAs($client, 'ines.morel');

        $this->assertNoHelp($client, $copy);
    }

    public function testATeacherSignedInAsAStudentSeesWhatTheStudentSees(): void
    {
        [$client, $ines, $copy] = $this->classroom();
        $crawler = $client->request('GET', '/teacher/students/'.$ines->getId());
        $client->submit($crawler->filter('form[action="/teacher/impersonate"]')->form());
        while ($client->getResponse()->isRedirect()) {
            $client->followRedirect();
        }
        self::assertSelectorTextContains('.px-contextbar--impersonation', 'Vous êtes connecté en tant que Inès Morel');

        $client->request('GET', '/d/'.$copy->getId());
        self::assertSelectorExists('.px-contextbar--impersonation');
        $this->assertNoHelp($client, $copy);
    }

    public function testTheCandidateOfAnExamHasNoWayToTheHelpWhileTheirSupervisorHas(): void
    {
        [$client, $session, $candidate] = $this->prepareExam(ledger: true);
        [$session, $candidate] = $this->startExam($client, $session, $candidate);
        $dossier = $candidate->getDossier() ?? throw new \LogicException('Copied.');
        $this->examAs($client, 'ines.morel');
        // Confined to their dossier: the help itself answers what every address outside it does.
        $this->assertNoHelp($client, $dossier, ['', '/accounting/entry', '/accounting/brouillard'], confined: true);

        $this->submitExam($client, $session, $candidate);
        $this->assertNoHelp($client, $dossier, ['', '/accounting/brouillard']);

        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', '/d/'.$dossier->getId().'/accounting/brouillard');
        self::assertResponseIsSuccessful();
        self::assertSame('/teacher/help/saisir-valider-corriger', $crawler->filter(self::MARK)->attr('href'));
    }

    /** @param list<string>|null $screens every screen of the table by default */
    private function assertNoHelp(KernelBrowser $client, Dossier $dossier, ?array $screens = null, bool $confined = false): void
    {
        foreach ($screens ?? array_keys(self::SCREENS) as $screen) {
            $crawler = $client->request('GET', '/d/'.$dossier->getId().$screen);
            self::assertResponseIsSuccessful($screen);
            self::assertCount(1, $crawler->filter('.px-topbar'), $screen);
            self::assertCount(0, $crawler->filter(self::MARK), $screen);
            self::assertCount(0, $crawler->filter('a[href*="/teacher"]'), $screen);
            // F1 and « ? » still open the shortcuts' sheet.
            self::assertStringContainsString('Raccourcis clavier', $crawler->text(), $screen);
        }
        foreach (['/teacher/help', '/teacher/help/processus-p1'] as $help) {
            $client->request('GET', $help);
            $confined ? self::assertFalse($client->getResponse()->isSuccessful(), $help) : self::assertResponseStatusCodeSame(404, $help);
        }
    }

    /**
     * BTS CG 1 and its teacher, Inès in it with a dossier of her own; prof.durand signed in.
     *
     * @return array{KernelBrowser, User, Dossier}
     */
    private function classroom(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.durand');
        $this->examAs($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin') ?? throw new \LogicException('Signed in.');
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $client->getContainer()->get(SchoolClasses::class)->addTeacher($cg1, $durand, $martin, new \DateTimeImmutable('2026-11-27 10:00'));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $this->examAs($client, 'ines.morel');
        $ines = $this->account($client, 'ines.morel') ?? throw new \LogicException('Signed in.');
        $copy = $this->savedDossier(DossierKind::Student, $ines, $client->getContainer()->get(SchoolYearRepository::class)->findCurrent());
        $this->examAs($client, 'prof.durand');

        return [$client, $ines, $copy];
    }
}
