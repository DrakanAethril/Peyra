<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\AssistanceLevel;
use App\Repository\Dossier\RestorePointRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Gateway\AccountingBehaviours;
use App\Service\Dossier\ClassDossiers;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Distribution\DistributionRefused;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Restore\Restorations;
use App\Service\Dossier\Restore\RestoreBatches;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRefused;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Follow\MissionComments;
use App\Service\Mission\Follow\PieceDispatches;
use App\Service\Mission\MissionRefused;
use App\Tests\Support\PreparesExam;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What an exam cuts (lot 6, step 6.1c): the exam's level and behaviour before the student's own and the
 * mission's, the guided entry closed; the candidate confined to their exam dossier while their time
 * runs, with an envelope that leads nowhere else; and every door that would let somebody act on a
 * candidate's dossier closed, each with its sentence.
 */
final class ExamCutsTest extends WebTestCase
{
    use PreparesExam;

    public function testTheExamLevelAndBehaviourComeFirstAndTheGuidedEntryIsClosed(): void
    {
        [$client, , $candidate] = $this->prepareExam('guided', 'let_enter');
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $ines = $entityManager->find(User::class, $candidate->getStudent()->getId()) ?? throw new \LogicException('Signed in.');
        $ines->setAssistanceLevel(AssistanceLevel::Warnings);
        $entityManager->flush();
        $dossier = $candidate->getDossier() ?? throw new \LogicException('Copied.');

        // The exam's « Guidé » wins over Inès's own « Avertissements », and its « Laisser saisir » over the mission's.
        self::assertSame(AssistanceLevel::Guided, $container->get(AssistanceLevels::class)->for($dossier));
        self::assertSame(AccountingBehaviour::LetEnter, $container->get(AccountingBehaviours::class)->for($dossier, AccountingModule::Purchasing));
        // Guided entry: open at « Guidé » anywhere else, closed in an exam - to a teacher too.
        $missions = $container->get(CurrentMission::class);
        self::assertFalse($missions->guidedEntryOpen($dossier, AssistanceLevel::Guided, false));
        self::assertFalse($missions->guidedEntryOpen($dossier, AssistanceLevel::Guided, true));
        self::assertFalse($missions->opensGuidedEntry($dossier));

        // Lucas's copy of an ordinary distribution would read his own level: the exam's is read for him too.
        foreach ($container->get(ExamCandidateRepository::class)->findBySession($candidate->getSession()) as $other) {
            self::assertSame(AssistanceLevel::Guided, $container->get(AssistanceLevels::class)->for($other->getDossier() ?? throw new \LogicException('Copied.')));
        }
    }

    public function testTheCandidateIsConfinedToTheirExamDossierWhileTheirTimeRuns(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        $dossierId = (int) $candidate->getDossier()?->getId();

        // Before the start nothing is confined: « Mes dossiers » answers.
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/dossiers');
        self::assertResponseIsSuccessful();

        [$session, $candidate] = $this->startExam($client, $session, $candidate);
        foreach (['/dossiers', '/', '/dossiers/aide-memoire', '/d/'.($dossierId + 1000), '/d/'.$dossierId.'0', '/about'] as $page) {
            $client->request('GET', $page);
            self::assertResponseRedirects('/d/'.$dossierId, null, $page);
        }
        $client->request('POST', '/d/'.($dossierId + 1000).'/date', ['date' => '2026-05-01']);
        self::assertResponseStatusCodeSame(404);
        $client->xmlHttpRequest('GET', '/dossiers');
        self::assertResponseStatusCodeSame(404);

        // Inside: the switcher shows the exam dossier alone, the avatar's menu only signs out, no restore points.
        $client->request('GET', '/d/'.$dossierId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.px-switcher--static');
        self::assertSelectorNotExists('#px-dossierswitch-panel');
        self::assertSelectorTextContains('#px-usermenu-panel', 'Se déconnecter');
        self::assertSelectorTextNotContains('#px-usermenu-panel', 'Mes dossiers');
        self::assertSelectorTextNotContains('#px-usermenu-panel', 'Aide-mémoire');
        $client->request('GET', '/d/'.$dossierId.'/company');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('main', 'Points de restauration');
        // Ctrl K: neither the restore points' screen nor « Poser un point de restauration ».
        $client->request('GET', '/d/'.$dossierId.'/search?q=restauration');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('restore-points', (string) $client->getResponse()->getContent());

        // Lucas has not started: he is not confined.
        $this->examAs($client, 'lucas.bernard');
        $client->request('GET', '/dossiers');
        self::assertResponseIsSuccessful();

        // Once she handed in, Inès is free again.
        $this->submitExam($client, $session, $candidate);
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/dossiers');
        self::assertResponseIsSuccessful();
    }

    public function testEveryDoorOnACandidatesDossierIsClosedOnceTheExamStarted(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        $container = $client->getContainer();
        $locks = $container->get(ExamLocks::class);
        $ines = $candidate->getDossier() ?? throw new \LogicException('Copied.');
        $durand = $session->getAuthor();
        $assignment = $session->getAssignment();

        // A comment or a pièce never reaches an exam, not even before its start.
        $this->refusedBy(MissionRefused::class, MissionComments::EXAM, static fn () => $container->get(MissionComments::class)->post($assignment, $ines, 'Courage', $durand, new \DateTimeImmutable()));
        $this->refusedBy(MissionRefused::class, 'Aucune pièce n’est envoyée à une épreuve.', static fn () => $container->get(PieceDispatches::class)->send($session->getDistribution(), 1, static fn (): bool => true, $durand, new \DateTimeImmutable()));
        self::assertNull($locks->refusal($ines));
        self::assertNull($locks->distributionRefusal($session->getDistribution()));

        // Inès starts alone: her dossier, and her session's distribution, are closed; Lucas's dossier is no longer reset either.
        [$session, $candidate] = $this->startExam($client, $session, $candidate);
        $locks = $container->get(ExamLocks::class);
        $ines = $candidate->getDossier() ?? throw new \LogicException('Copied.');
        $durand = $session->getAuthor();
        $now = new \DateTimeImmutable();
        $start = $container->get(RestorePointRepository::class)->findStart($ines) ?? throw new \LogicException('Posed by the distribution.');
        $this->refusedBy(RestoreRefused::class, ExamLocks::STARTED, static fn () => $container->get(RestorePoints::class)->pose($ines, 'Avant', $durand, $now));
        $this->refusedBy(RestoreRefused::class, ExamLocks::STARTED, static fn () => $container->get(Restorations::class)->returnTo($start, false, $durand, $now));
        $this->refusedBy(RestoreRefused::class, ExamLocks::STARTED, static fn () => $container->get(RestorePoints::class)->delete($start, $durand));
        $this->refusedBy(ExamRefused::class, ExamLocks::STARTED, static fn () => $container->get(DossierDates::class)->move($ines, new \DateTimeImmutable('2026-05-01'), $durand, $now));
        $this->refusedBy(DistributionRefused::class, ExamLocks::SESSION_STARTED, static fn () => $container->get(Distributions::class)->moveDate($session->getDistribution(), new \DateTimeImmutable('2026-05-01'), $durand, $now, static fn (): bool => true));
        self::assertSame(ExamLocks::SESSION_STARTED, $container->get(Distributions::class)->withdraw($session->getDistribution(), $session->getDistribution()->getTitle(), $durand));
        $this->refusedBy(ExamRefused::class, ExamLocks::STARTED, static fn () => $container->get(DossierEraser::class)->deleteDossier($ines));
        $dossiers = array_map(static fn ($one): Dossier => $one->getDossier() ?? throw new \LogicException('Copied.'), $container->get(ExamCandidateRepository::class)->findBySession($session));
        $outcome = $container->get(RestoreBatches::class)->resetToStart($container->get(ClassDossiers::class)->rowsOf($dossiers), false, $durand, $now);
        self::assertSame(0, $outcome->done);
        self::assertCount(2, $outcome->skipped);
        self::assertStringStartsWith('cette distribution est celle d’une épreuve commencée', $outcome->skipped[0]['reason']);

        // Through the screens: the candidate poses no point (404), the follow-up leads to the supervision, nobody enters her account.
        $this->examAs($client, 'ines.morel');
        $crawler = $client->request('GET', '/d/'.$ines->getId().'/restore-points/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/d/'.$ines->getId().'/restore-points"]');
        $client->request('POST', '/d/'.$ines->getId().'/restore-points', ['name' => 'Avant']);
        self::assertResponseStatusCodeSame(404);
        $this->examAs($client, 'prof.durand');
        $client->request('GET', '/teacher/missions/'.$session->getAssignment()->getId().'/follow');
        self::assertResponseRedirects('/teacher/exams/'.$session->getId().'/live');
        $client->request('GET', '/teacher/missions/'.$session->getAssignment()->getId().'/follow/'.$ines->getId().'/comment');
        self::assertResponseRedirects('/teacher/exams/'.$session->getId().'/live');
        $client->request('GET', '/?_switch_user='.urlencode($candidate->getStudent()->getUserIdentifier()));
        self::assertResponseStatusCodeSame(404);
        unset($crawler);
    }

    /**
     * @param class-string<\Throwable> $class
     * @param callable(): mixed        $gesture
     */
    private function refusedBy(string $class, string $sentence, callable $gesture): void
    {
        try {
            $gesture();
            self::fail('The door let the gesture through: '.$sentence);
        } catch (\Throwable $refused) {
            self::assertInstanceOf($class, $refused);
            $message = $refused instanceof MissionRefused ? implode(' ', $refused->errors) : $refused->getMessage();
            self::assertSame($sentence, $message);
        }
    }
}
