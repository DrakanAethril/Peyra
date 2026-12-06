<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamCandidateState;
use App\Enum\Exam\ExamEventKind;
use App\Enum\Exam\ExamPresenceState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSupervision;
use App\Tests\Support\ReadsItsOwnTrail;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Conducting an exam (lot 6, step 6.1d): an extension needs a reason and a time still under way; a
 * suspension stops every clock and the resumption moves each deadline back by its length; closing writes
 * the candidates who never started absent and deletes nothing; the candidate's page notes their presence,
 * and a silence while their time ran is a resumption the supervision offers to give back; the supervision
 * is read in a fixed number of queries. Times worked out by hand from a start at 14 h 00.
 */
final class ExamSupervisionTest extends KernelTestCase
{
    use SavesDossiers;
    use ReadsItsOwnTrail;

    private const string NOW = '2026-12-06 14:00:00';
    private const string NBSP = "\u{00A0}";

    private SchoolClass $schoolClass;
    private User $teacher;
    private Mission $mission;

    /** @var list<User> Bernard Lucas, Fabre Chloé, Morel Inès (+ 33 %) */
    private array $students = [];

    protected function setUp(): void
    {
        self::bootKernel();
        parent::setUp();
        $at = new \DateTimeImmutable(self::NOW);
        $entityManager = $this->entityManager();
        $template = $this->savedDossier(DossierKind::Template, null);
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $this->schoolClass = new SchoolClass($year, 'BTS CG 2 surveillée', ClassLevel::Second, $at);
        $this->teacher = new User('uid:watch', 'prof.watch', 'Prof Watch', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], $at);
        foreach ([$year, $this->schoolClass, $this->teacher] as $entity) {
            $entityManager->persist($entity);
        }
        foreach (['Bernard Lucas', 'Fabre Chloé', 'Morel Inès'] as $index => $name) {
            $student = new User('uid:watch'.$index, 'watch'.$index, $name, AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
            $entityManager->persist($student);
            $entityManager->persist(new Enrolment($student, $this->schoolClass, EnrolmentOrigin::Manual, $at, null));
            $this->students[] = $student;
        }
        $this->students[2]->setExtraTimePercent(33);
        $this->mission = new Mission($template, $this->teacher, 'Contrôler les achats d’avril', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, $at);
        $entityManager->persist($this->mission);
        $entityManager->flush();
    }

    public function testAnExtensionNeedsAReasonAndATimeStillUnderWay(): void
    {
        $session = $this->prepared($this->students);
        [$lucas, $chloe, $ines] = $this->candidates($session);
        $sessions = $this->sessions();
        $start = new \DateTimeImmutable(self::NOW);

        $this->refused('Bernard Lucas n’a pas commencé', fn () => $sessions->extend($lucas, 5, 'Coupure', $this->teacher, $start));
        $sessions->start($session, null, $this->teacher, $start);
        $this->refused('Indiquez le motif de la prolongation', fn () => $sessions->extend($lucas, 5, '  ', $this->teacher, $start));
        $this->refused('Ajoutez de 1 à 120 minutes.', fn () => $sessions->extend($lucas, 0, 'Coupure', $this->teacher, $start));
        $this->refused('Ajoutez de 1 à 120 minutes.', fn () => $sessions->extend($lucas, 121, 'Coupure', $this->teacher, $start));

        // 14 h 30: 5 minutes for Lucas, whose 120 minutes ended at 16 h 00: now 16 h 05.
        $sessions->extend($lucas, 5, 'Coupure réseau du poste 12', $this->teacher, $start->modify('+30 minutes'));
        self::assertSame($start->getTimestamp() + 125 * 60, ExamLocks::timeOf($lucas, $start->modify('+30 minutes'))->deadline);
        $extended = $this->events($session, ExamEventKind::Extended);
        self::assertCount(1, $extended);
        self::assertSame('5'.self::NBSP.'min accordées à Bernard Lucas (fin à 16'.self::NBSP.'h'.self::NBSP.'05) : Coupure réseau du poste 12', $extended[0]->getSentence());

        // Inès hands in at 15 h 00: her deadline is passed for good; Chloé's 16 h 00 too, at 16 h 01.
        self::getContainer()->get(ExamCandidates::class)->submit($ines, $ines->getStudent(), $start->modify('+60 minutes'));
        $this->refused('Morel Inès a rendu son travail', fn () => $sessions->extend($ines, 5, 'Coupure', $this->teacher, $start->modify('+61 minutes')));
        $this->refused('Le temps de Fabre Chloé est écoulé : une échéance passée est définitive.', fn () => $sessions->extend($chloe, 5, 'Coupure', $this->teacher, $start->modify('+121 minutes')));
    }

    public function testASuspensionStopsEveryClockAndTheResumptionMovesEachDeadlineBack(): void
    {
        $session = $this->prepared($this->students);
        [$lucas, , $ines] = $this->candidates($session);
        $sessions = $this->sessions();
        $start = new \DateTimeImmutable(self::NOW);

        $this->refused('Aucun candidat n’est en cours', fn () => $sessions->suspend($session, 'Alarme', $this->teacher, $start));
        $sessions->start($session, null, $this->teacher, $start);
        $this->refused('Indiquez le motif de la suspension', fn () => $sessions->suspend($session, '', $this->teacher, $start));

        // Suspended from 14 h 10 to 14 h 12.
        $sessions->suspend($session, 'Alarme incendie', $this->teacher, $start->modify('+10 minutes'));
        $this->refused('L’épreuve est déjà suspendue.', fn () => $sessions->suspend($session, 'Encore', $this->teacher, $start->modify('+11 minutes')));
        $during = ExamLocks::timeOf($lucas, $start->modify('+11 minutes'));
        self::assertSame(ExamCandidateState::Suspended, $during->state);
        self::assertSame(110 * 60, $during->remainingSeconds(), 'Le temps restant ne bouge plus pendant la suspension.');

        $sessions->resume($session, $this->teacher, $start->modify('+12 minutes'));
        $this->refused('L’épreuve n’est pas suspendue.', fn () => $sessions->resume($session, $this->teacher, $start->modify('+13 minutes')));
        // Lucas: 16 h 00 + 2 min; Inès (160 min): 16 h 40 + 2 min.
        self::assertSame($start->getTimestamp() + 122 * 60, ExamLocks::timeOf($lucas, $start->modify('+13 minutes'))->deadline);
        self::assertSame($start->getTimestamp() + 162 * 60, ExamLocks::timeOf($ines, $start->modify('+13 minutes'))->deadline);
        self::assertSame('Épreuve suspendue à 14'.self::NBSP.'h'.self::NBSP.'10 pour 3 candidats : Alarme incendie', $this->events($session, ExamEventKind::Suspended)[0]->getSentence());
        self::assertStringContainsString('après 2'.self::NBSP.'min de suspension', $this->events($session, ExamEventKind::Resumed)[0]->getSentence());
    }

    public function testClosingWritesTheNeverStartedAbsentAndDeletesNothing(): void
    {
        $session = $this->prepared($this->students);
        [$lucas, $chloe, $ines] = $this->candidates($session);
        $sessions = $this->sessions();
        $start = new \DateTimeImmutable(self::NOW);

        $this->refused('L’épreuve n’a pas commencé : supprimez-la plutôt.', fn () => $sessions->close($session, $this->teacher, $start));
        $sessions->start($session, $lucas, $this->teacher, $start);
        $this->refused('Un candidat est encore en cours', fn () => $sessions->close($session, $this->teacher, $start->modify('+10 minutes')));

        // 17 h 00: Lucas's time is over (written now), Chloé and Inès never started.
        $sessions->close($session, $this->teacher, $start->modify('+3 hours'));
        $this->entityManager()->refresh($session);
        self::assertTrue($session->isClosed());
        foreach ([$lucas, $chloe, $ines] as $candidate) {
            $this->entityManager()->refresh($candidate);
        }
        self::assertNotNull($lucas->getSettledAt());
        self::assertNull($lucas->getAbsentAt());
        self::assertNotNull($chloe->getAbsentAt());
        self::assertNotNull($ines->getAbsentAt());
        self::assertCount(2, $this->events($session, ExamEventKind::Absent));
        self::assertSame('Épreuve close à 17'.self::NBSP.'h'.self::NBSP.'00 ; absents : Fabre Chloé, Morel Inès', $this->events($session, ExamEventKind::Closed)[0]->getSentence());
        self::assertCount(1, $this->events($session, ExamEventKind::TimeUp));
        self::assertCount(1, $this->audit(AuditAction::ExamClosed));
        self::assertCount(3, $this->candidates($session), 'Rien n’est supprimé.');
        $this->refused('L’épreuve est close', fn () => $sessions->start($session, $chloe, $this->teacher, $start->modify('+3 hours')));
        $this->refused('L’épreuve est déjà close.', fn () => $sessions->close($session, $this->teacher, $start->modify('+3 hours')));
    }

    public function testThePageNotesPresenceAndASilenceWhileTheTimeRanIsOfferedBack(): void
    {
        $session = $this->prepared($this->students);
        [$lucas] = $this->candidates($session);
        $start = new \DateTimeImmutable(self::NOW);
        $candidates = self::getContainer()->get(ExamCandidates::class);

        // 13 h 55 on the waiting page: first sighting; 10 s later, nothing is written again.
        $candidates->notePresence($lucas, $start->modify('-5 minutes'));
        $this->entityManager()->refresh($lucas);
        self::assertEquals($start->modify('-5 minutes'), $lucas->getFirstSeenAt());
        $candidates->notePresence($lucas, $start->modify('-5 minutes +10 seconds'));
        $this->entityManager()->refresh($lucas);
        self::assertEquals($start->modify('-5 minutes'), $lucas->getLastSeenAt(), 'Au plus une écriture toutes les 25 s.');
        self::assertSame('Bernard Lucas vu pour la première fois à 13'.self::NBSP.'h'.self::NBSP.'55, sur la page d’attente', $this->events($session, ExamEventKind::FirstSeen)[0]->getSentence());

        // Started at 14 h 00; seen at 14 h 01 (60 s of his time: no resumption), at 14 h 02, then silent until 14 h 08.
        $this->sessions()->start($session, null, $this->teacher, $start);
        foreach (['+1 minute', '+2 minutes', '+8 minutes'] as $at) {
            $this->entityManager()->refresh($lucas);
            $candidates->notePresence($lucas, $start->modify($at));
        }
        $again = $this->events($session, ExamEventKind::SeenAgain);
        self::assertCount(1, $again);
        self::assertSame('Bernard Lucas revu après 6'.self::NBSP.'min d’absence (de 14'.self::NBSP.'h'.self::NBSP.'02 à 14'.self::NBSP.'h'.self::NBSP.'08)', $again[0]->getSentence());

        // The supervision at 14 h 08 (another request: the sighting was written by an UPDATE): Lucas
        // connected, 6 minutes to give back; the others never seen.
        $this->entityManager()->refresh($lucas);
        $view = self::getContainer()->get(ExamSupervision::class)->read($session, $start->modify('+8 minutes'));
        self::assertSame(ExamPresenceState::Connected, $view->rows[0]->presence->state);
        self::assertSame(6, $view->rows[0]->lostMinutes);
        self::assertSame('Temps perdu lors d’une coupure de 14'.self::NBSP.'h'.self::NBSP.'02 à 14'.self::NBSP.'h'.self::NBSP.'08', $view->rows[0]->lostReason);
        self::assertSame(ExamPresenceState::NeverSeen, $view->rows[1]->presence->state);
        self::assertSame(['connected' => 1, 'running' => 3, 'finished' => 0, 'startable' => 0], $view->counts);

        // Given back: nothing waits any more; at 14 h 12 he reads « absent depuis 4 min ».
        $this->sessions()->extend($lucas, 6, (string) $view->rows[0]->lostReason, $this->teacher, $start->modify('+9 minutes'));
        $view = self::getContainer()->get(ExamSupervision::class)->read($session, $start->modify('+12 minutes'));
        self::assertNull($view->rows[0]->lostMinutes);
        self::assertSame('absent depuis 4'.self::NBSP.'min', $view->rows[0]->presence->text());
    }

    public function testTheSupervisionIsReadInAFixedNumberOfQueries(): void
    {
        $small = $this->prepared([$this->students[0]]);
        $large = $this->prepared($this->students);
        $start = new \DateTimeImmutable(self::NOW);
        foreach ([$small, $large] as $session) {
            $this->sessions()->start($session, null, $this->teacher, $start);
            $candidates = $this->candidates($session);
            $this->sessions()->extend($candidates[0], 5, 'Coupure', $this->teacher, $start->modify('+5 minutes'));
            foreach ($candidates as $candidate) {
                self::getContainer()->get(ExamCandidates::class)->notePresence($candidate, $start->modify('+6 minutes'));
            }
        }

        $counts = [];
        foreach ([$small, $large] as $session) {
            $this->entityManager()->clear();
            $session = $this->entityManager()->find(ExamSession::class, $session->getId()) ?? throw new \LogicException('Prepared.');
            /** @var DebugDataHolder $holder */
            $holder = self::getContainer()->get('doctrine.debug_data_holder');
            $holder->reset();
            $view = self::getContainer()->get(ExamSupervision::class)->read($session, $start->modify('+10 minutes'));
            foreach ($view->rows as $row) {
                $row->candidate->getCopy()->getState();
                $row->candidate->getStudent()->getSortName();
            }
            $counts[] = \count($holder->getData()['default'] ?? []);
        }

        self::assertGreaterThan(0, $counts[0]);
        self::assertSame($counts[0], $counts[1], 'Un candidat ou trois : la supervision se lit en autant de requêtes.');
    }

    /** @param list<User> $students */
    private function prepared(array $students): ExamSession
    {
        $at = new \DateTimeImmutable('2026-12-06 10:00');
        $plan = ExamPlan::of($this->schoolClass, $students, $this->mission, $this->teacher, new ExamChoices((int) $this->mission->getId(), 'mock', '', '120', '2026-12-10', '14:00', null, [], 'none', 'let_enter', '', []), $at);
        $session = $this->sessions()->prepare($plan, $this->teacher, $at, bin2hex(random_bytes(16)));
        $this->runAll($session->getDistribution());

        return $session;
    }

    /** @return list<ExamCandidate> by name */
    private function candidates(ExamSession $session): array
    {
        return self::getContainer()->get(ExamCandidateRepository::class)->findBySession($session);
    }

    /** @return list<\App\Entity\Exam\ExamEvent> */
    private function events(ExamSession $session, ExamEventKind $kind): array
    {
        return self::getContainer()->get(ExamEventRepository::class)->findBySessionAndKinds($session, [$kind]);
    }

    private function runAll(Distribution $distribution): void
    {
        foreach (self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            self::assertTrue(self::getContainer()->get(DistributionRunner::class)->make($id, new \DateTimeImmutable('2026-12-06 10:01')));
        }
    }

    private function refused(string $sentence, callable $gesture): void
    {
        try {
            $gesture();
            self::fail('Refusé : '.$sentence);
        } catch (ExamRefused $refused) {
            self::assertStringStartsWith($sentence, $refused->getMessage());
        }
    }

    private function sessions(): ExamSessions
    {
        return self::getContainer()->get(ExamSessions::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
