<?php

declare(strict_types=1);

namespace App\Tests\Controller\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Security\Voter\DossierVoter;
use App\Service\Dossier\DossierContext;
use App\Service\Exam\ExamJournal;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\PreparesExam;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The journal, the correction and the lifted freeze of an exam (lot 6, step 6.1f): the journal is its
 * author's, filtered by candidate and event, exported with a reason that starts with « = » made inert; a
 * mock exam played by two candidates - one right, one with two gaps - is compared in the mission's
 * correction, headed by the exam and the time granted, and published; an « Épreuve » is corrected but never
 * published; « Lever le gel » makes a working copy the candidate may write in, the original staying frozen.
 */
final class ExamJournalCorrectionTest extends WebTestCase
{
    use BuildsLedger;
    use PreparesExam;

    public function testTheJournalIsItsAuthorsFilteredAndExportedWithItsReasonsMadeInert(): void
    {
        [$client, $session, $ines] = $this->prepareExam();
        [$session, $ines] = $this->startExam($client, $session, null);
        $now = new \DateTimeImmutable();
        $client->getContainer()->get(ExamSessions::class)->extend($ines, 10, '=SOMME(1;1) : coupure de courant', $session->getAuthor(), $now);
        // A line whose text starts with « = » (a name typed by a person): inert in the file.
        $client->getContainer()->get(ExamJournal::class)->record($session, null, ExamEventKind::Updated, $now, '=cmd', '=1+1 : réglage');
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $journal = '/teacher/exams/'.$session->getId().'/journal';

        $this->examAs($client, 'prof.durand');
        $client->request('GET', $journal);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Prolongation');
        self::assertSelectorTextContains('table', 'Épreuve préparée');
        $text = $client->getCrawler()->filter('table')->text();
        self::assertLessThan(strpos($text, 'Prolongation'), strpos($text, 'Épreuve préparée'), 'oldest first');

        $client->request('GET', $journal.'?event=extended');
        self::assertSelectorTextContains('table', 'Prolongation');
        self::assertSelectorTextNotContains('table', 'Épreuve préparée');
        $client->request('GET', $journal.'?candidate='.$ines->getId());
        self::assertSelectorTextNotContains('table', 'Épreuve préparée', 'a line of the whole session shows for no candidate');
        $client->request('GET', $journal.'?candidate=');
        self::assertResponseIsSuccessful();

        $client->request('GET', $journal.'/export.csv?event=extended');
        self::assertResponseIsSuccessful();
        $csv = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('=SOMME(1;1) : coupure de courant', $csv, 'the reason is in the file');
        self::assertStringNotContainsString('Épreuve préparée', $csv);
        $client->request('GET', $journal.'/export.csv?event=updated');
        self::assertStringContainsString("'=1+1 : réglage", (string) $client->getResponse()->getContent(), 'a cell that starts with = is guarded');
        self::assertStringContainsString("'=cmd", (string) $client->getResponse()->getContent());
        $client->request('GET', $journal.'/export.xlsx');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('PK', (string) $client->getResponse()->getContent());
        $client->request('GET', $journal.'.pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF-', (string) $client->getResponse()->getContent());

        foreach (['lucas.bernard', 'ines.morel', 'prof.martin'] as $other) {
            $this->examAs($client, $other);
            foreach ([$journal, $journal.'/export.csv', $journal.'.pdf'] as $url) {
                $client->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $other.' '.$url);
            }
        }
    }

    public function testAMockExamIsComparedWithTheTimeGrantedAndPublished(): void
    {
        [$client, $session, $ines] = $this->prepareExam(ledger: true);
        $container = $client->getContainer();
        $context = $container->get(DossierContext::class);
        $now = new \DateTimeImmutable();
        $durand = $session->getAuthor();
        $mission = $session->getMission();
        $answerKeys = $container->get(AnswerKeys::class);
        $key = $answerKeys->play($mission, $durand, $now);
        $context->within($key, function () use ($key): void {
            $this->entry($key, 'ACH', '2026-03-12', 'FA-1', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $this->entry($key, 'BQ', '2026-03-14', 'RLV-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $answerKeys->record($mission, $durand, $now);
        [$session, $ines] = $this->startExam($client, $session, null);
        $lucas = $this->candidateNamed($client, $session, 'lucas.bernard');
        $context->within($ines->getDossier() ?? throw new \LogicException('Copied.'), function () use ($ines): void {
            $dossier = $ines->getDossier();
            \assert($dossier instanceof Dossier);
            $this->entry($dossier, 'ACH', '2026-03-12', 'FA-1', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $this->entry($dossier, 'BQ', '2026-03-14', 'RLV-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $context->within($lucas->getDossier() ?? throw new \LogicException('Copied.'), function () use ($lucas): void {
            $dossier = $lucas->getDossier();
            \assert($dossier instanceof Dossier);
            $this->entry($dossier, 'ACH', '2026-03-12', 'FA-1', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });
        $context->reset();
        [$session, $ines] = $this->submitExam($client, $session, $ines);
        $lucas = $this->candidateNamed($client, $session, 'lucas.bernard');
        $assignment = (int) $session->getAssignment()->getId();
        $correction = '/teacher/missions/'.$assignment.'/correction';

        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher/exams/'.$session->getId().'/after');
        self::assertSelectorExists('a[href="'.$correction.'"]');
        self::assertSelectorTextContains('main', 'Corriger');

        $client->request('GET', $correction);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Épreuve blanche · '.$session->getTitle());
        self::assertSelectorExists('form[action$="/publish"]');
        $client->request('GET', $correction.'?view=errors');
        self::assertSelectorTextContains('table', 'FA-1 : compte 607000 au lieu de 601000');
        self::assertSelectorTextContains('table', 'Écriture manquante : pièce RLV-1');

        $client->request('GET', $correction.'/'.$ines->getDossier()?->getId());
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/plus 40\p{Z}min de temps majoré/u', $client->getCrawler()->filter('main')->text());
        self::assertSelectorTextContains('main', 'Dossier d’épreuve figé, lu tel qu’il est');
        self::assertSelectorTextContains('.px-badge', 'Aucun écart');
        $client->request('GET', $correction.'/'.$lucas->getDossier()?->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Temps accordé à Lucas Bernard');
        self::assertSelectorTextContains('.px-badge', '2 écarts');

        $crawler = $client->request('GET', $correction);
        $token = (string) $crawler->filter('form[action$="/publish"] input[name="_token"]')->attr('value');
        $client->request('POST', $correction.'/publish', ['_token' => $token]);
        self::assertResponseRedirects($correction, 303);
        $assignmentRow = $container->get(MissionAssignmentRepository::class)->find($assignment);
        $container->get(EntityManagerInterface::class)->refresh($assignmentRow);
        self::assertTrue($assignmentRow->isCorrectionPublished());

        // Read like any received correction, in the frozen dossier.
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/d/'.$ines->getDossier()?->getId().'/mission/'.$assignment.'/correction');
        self::assertResponseIsSuccessful();
    }

    public function testTheCorrectionOfAnExamIsNeverPublished(): void
    {
        [$client, $session, $ines] = $this->prepareExam(kind: 'exam');
        $assignment = (int) $session->getAssignment()->getId();
        $correction = '/teacher/missions/'.$assignment.'/correction';

        $this->examAs($client, 'prof.durand');
        $client->request('GET', $correction);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Épreuve · '.$session->getTitle());
        self::assertSelectorNotExists('form[action$="/publish"]');
        self::assertSelectorTextContains('main', 'jamais montrés au candidat');

        // A forged POST refuses too, with a sentence (the token comes from a copy's own form).
        $container = $client->getContainer();
        $crawler = $client->request('GET', $correction.'/'.$ines->getDossier()?->getId());
        $csrf = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');
        $client->request('POST', $correction.'/publish', ['_token' => $csrf]);
        self::assertResponseRedirects($correction, 303);
        $row = $container->get(MissionAssignmentRepository::class)->find($assignment);
        $container->get(EntityManagerInterface::class)->refresh($row);
        self::assertFalse($row->isCorrectionPublished());
    }

    public function testLiftingTheFreezeMakesAWorkingCopyAndLeavesTheOriginalFrozen(): void
    {
        [$client, $session, $ines] = $this->prepareExam();
        $original = (int) $ines->getDossier()?->getId();
        [$session, $ines] = $this->startExam($client, $session, $ines);
        $unfreeze = '/teacher/exams/'.$session->getId().'/candidates/'.$ines->getId().'/unfreeze';
        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher/exams/'.$session->getId());
        $csrf = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        // Her time runs: refused.
        $client->request('POST', $unfreeze, ['_token' => $csrf, 'reason' => 'Pour voir']);
        self::assertResponseRedirects('/teacher/exams/'.$session->getId().'/after', 303);
        self::assertSame(0, $this->copiesOf($client, $session, $ines));

        [$session, $ines] = $this->submitExam($client, $session, $ines);
        $this->examAs($client, 'prof.durand');
        $crawler = $client->request('GET', '/teacher/exams/'.$session->getId().'/after');
        self::assertSelectorExists('form[action="'.$unfreeze.'"] input[name="reason"][required]');
        $csrf = (string) $crawler->filter('form[action="'.$unfreeze.'"] input[name="_token"]')->attr('value');

        // No reason: refused.
        $client->request('POST', $unfreeze, ['_token' => $csrf, 'reason' => '  ']);
        self::assertSame(0, $this->copiesOf($client, $session, $ines));

        $client->request('POST', $unfreeze, ['_token' => $csrf, 'reason' => 'Oral : revoir une écriture avec le candidat']);
        self::assertResponseRedirects('/teacher/exams/'.$session->getId().'/after', 303);
        self::assertSame(1, $this->copiesOf($client, $session, $ines));
        $crawler = $client->request('GET', '/teacher/exams/'.$session->getId().'/after');
        self::assertSelectorTextContains('main', 'Copie de travail');

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $container->get(ExamLocks::class)->reset();
        $event = $container->get(ExamEventRepository::class)->findBySessionAndKinds($container->get(ExamEventRepository::class)->findBySession($session)[0]->getSession(), [ExamEventKind::Unfrozen])[0];
        self::assertStringContainsString('Oral : revoir une écriture avec le candidat', $event->getSentence());
        $copy = $container->get(DossierRepository::class)->find($event->getDetails()['dossier']) ?? throw new \LogicException('Copied.');
        self::assertNotSame($original, $copy->getId());
        self::assertSame(DossierKind::Student, $copy->getKind());
        self::assertSame('ines.morel', $copy->getOwner()?->getLogin());
        self::assertSame($session->getTitle().' (après l’épreuve)', $copy->getLibraryTitle());
        // The original is still frozen, the copy is Inès's and writable; her teacher reads and writes it too.
        $now = new \DateTimeImmutable();
        $originalLock = $container->get(ExamLocks::class)->of($container->get(DossierRepository::class)->find($original) ?? throw new \LogicException('Kept.'), $now);
        self::assertNotNull($originalLock);
        self::assertTrue($originalLock->time->isFinished());
        self::assertNull($container->get(ExamLocks::class)->of($copy, $now), 'the copy is no exam dossier');
        $inesUser = $entityManager->find(User::class, $ines->getStudent()->getId()) ?? throw new \LogicException('Kept.');
        $storage = $container->get(TokenStorageInterface::class);
        $storage->setToken(new UsernamePasswordToken($inesUser, 'main', $inesUser->getRoles()));
        $authorization = $container->get('security.authorization_checker');
        self::assertTrue($authorization->isGranted(DossierVoter::EDIT, $copy));
        self::assertFalse($authorization->isGranted(DossierVoter::EDIT, $container->get(DossierRepository::class)->find($original)));
        self::assertTrue($authorization->isGranted(DossierVoter::VIEW, $copy));

        // « Mes dossiers » names it by its own title; the trail of both dossiers says why.
        $this->examAs($client, 'ines.morel');
        $client->request('GET', '/dossiers');
        self::assertSelectorTextContains('main', $session->getTitle().' (après l’épreuve)');

        // Another candidate's teacher gets nothing: only the author lifts, a stale form is a 404.
        $this->examAs($client, 'prof.martin');
        $client->request('POST', $unfreeze, ['_token' => $csrf, 'reason' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->examAs($client, 'ines.morel');
        $client->request('POST', $unfreeze, ['_token' => $csrf, 'reason' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    private function candidateNamed(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, \App\Entity\Exam\ExamSession $session, string $login): \App\Entity\Exam\ExamCandidate
    {
        foreach ($client->getContainer()->get(ExamCandidateRepository::class)->findBySession($session) as $candidate) {
            if ($login === $candidate->getStudent()->getLogin()) {
                return $candidate;
            }
        }
        throw new \LogicException('A candidate of this exam.');
    }

    private function copiesOf(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, \App\Entity\Exam\ExamSession $session, \App\Entity\Exam\ExamCandidate $candidate): int
    {
        $events = $client->getContainer()->get(ExamEventRepository::class)->findBySessionAndKinds($session, [ExamEventKind::Unfrozen]);

        return \count(array_filter($events, static fn ($event): bool => $event->getCandidate()?->getId() === $candidate->getId()));
    }
}
