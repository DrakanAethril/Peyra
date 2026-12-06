<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Exam\ExamSuspension;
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
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\EventListener\ExamGate;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Security\Voter\DossierVoter;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLock;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettlements;
use App\Tests\Support\ReadsItsOwnTrail;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * An exam's time (lot 6, step 6.1b): the start given to every ready candidate at once or to one, never
 * during a suspension; the barrier before, during and after a candidate's time, the grace seconds; the
 * dossier's EDIT and SET_DATE once the candidate started; « Rendre mon travail » once (two tabs), refused
 * after the deadline; the end written once by the settlement, with no worker.
 */
final class ExamTimeTest extends KernelTestCase
{
    use SavesDossiers;
    use ReadsItsOwnTrail;

    private const string NOW = '2026-12-06 14:00:00';

    private Dossier $template;
    private SchoolClass $schoolClass;
    private User $teacher;
    private Mission $mission;

    /** @var list<User> */
    private array $students = [];

    protected function setUp(): void
    {
        self::bootKernel();
        parent::setUp();
        $at = new \DateTimeImmutable(self::NOW);
        $entityManager = $this->entityManager();
        $this->template = $this->savedDossier(DossierKind::Template, null);
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $this->schoolClass = new SchoolClass($year, 'BTS CG 2 chrono', ClassLevel::Second, $at);
        $this->teacher = new User('uid:chrono', 'prof.chrono', 'Prof Chrono', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], $at);
        foreach ([$year, $this->schoolClass, $this->teacher] as $entity) {
            $entityManager->persist($entity);
        }
        foreach (['Bernard Lucas', 'Fabre Chloé', 'Morel Inès'] as $index => $name) {
            $student = new User('uid:chrono'.$index, 'chrono'.$index, $name, AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
            $entityManager->persist($student);
            $entityManager->persist(new Enrolment($student, $this->schoolClass, EnrolmentOrigin::Manual, $at, null));
            $this->students[] = $student;
        }
        $this->students[2]->setExtraTimePercent(33);
        $this->mission = new Mission($this->template, $this->teacher, 'Contrôler les achats d’avril', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, $at);
        $entityManager->persist($this->mission);
        $entityManager->flush();
    }

    public function testTheCommonStartGivesEveryReadyCandidateTheSameInstantAndALatecomerStartsAlone(): void
    {
        $session = $this->prepared(2);
        $sessions = self::getContainer()->get(ExamSessions::class);
        $now = new \DateTimeImmutable(self::NOW);

        $result = $sessions->start($session, null, $this->teacher, $now);

        self::assertCount(2, $result['started']);
        self::assertSame(['Morel Inès'], $result['notReady'], 'Une copie pas prête n’est pas démarrée, et elle est nommée.');
        [$lucas, $chloe, $ines] = $this->candidates($session);
        self::assertEquals($now, $lucas->getStartedAt());
        self::assertEquals($now, $chloe->getStartedAt());
        self::assertNull($ines->getStartedAt());

        // Inès' copy made later: she starts alone, 25 minutes late, with her own 160 minutes.
        $this->runAll($session->getDistribution());
        $late = $now->modify('+25 minutes');
        $sessions->start($session, $ines, $this->teacher, $late);
        self::assertEquals($late, $ines->getStartedAt());
        self::assertSame($late->getTimestamp() + 160 * 60, ExamLocks::timeOf($ines, $late)->deadline);

        try {
            $sessions->start($session, null, $this->teacher, $late);
            self::fail('Tout le monde a commencé.');
        } catch (ExamRefused $refused) {
            self::assertSame('Tous les candidats ont déjà commencé.', $refused->getMessage());
        }
        $kinds = array_map(static fn ($event): ExamEventKind => $event->getKind(), self::getContainer()->get(ExamEventRepository::class)->findBySession($session));
        self::assertContains(ExamEventKind::Started, $kinds);
        self::assertContains(ExamEventKind::CandidateStarted, $kinds);
        self::assertCount(3, $this->audit(AuditAction::ExamStarted));
    }

    public function testNobodyStartsDuringASuspension(): void
    {
        $session = $this->prepared(3);
        $this->entityManager()->persist(new ExamSuspension($session, new \DateTimeImmutable(self::NOW), 'Panne de réseau', $this->teacher));
        $this->entityManager()->flush();

        $this->expectException(ExamRefused::class);
        $this->expectExceptionMessage('L’épreuve est suspendue');
        self::getContainer()->get(ExamSessions::class)->start($session, null, $this->teacher, new \DateTimeImmutable(self::NOW));
    }

    public function testTheGateLetsTheCandidateWorkDuringTheirTimeOnly(): void
    {
        $session = $this->prepared(3);
        [$lucas] = $this->candidates($session);
        $student = $lucas->getStudent();
        $start = new \DateTimeImmutable(self::NOW);

        // Before the start: the candidate waits, the teacher prepares.
        $before = $this->lockAt($lucas, $start);
        self::assertSame('L’épreuve n’a pas commencé : attendez le signal de votre enseignant.', ExamGate::refusal($before, $student, true, false));
        self::assertNull(ExamGate::refusal($before, $this->teacher, false, false));

        self::getContainer()->get(ExamSessions::class)->start($session, $lucas, $this->teacher, $start);
        // During: the candidate writes, the teacher reads and writes nothing.
        $during = $this->lockAt($lucas, $start->modify('+1 hour'));
        self::assertNull(ExamGate::refusal($during, $student, false, false));
        self::assertNull(ExamGate::refusal($during, $this->teacher, true, false));
        self::assertSame('Épreuve en cours : seul le candidat travaille dans son dossier.', ExamGate::refusal($during, $this->teacher, false, false));
        self::assertSame('Pendant une épreuve, le travail se rend par « Rendre mon travail ».', ExamGate::refusal($during, $student, false, true));

        // The deadline (16 h 00): a write arriving 4 seconds after it passes, 5 seconds after it no more.
        self::assertNull(ExamGate::refusal($this->lockAt($lucas, $start->modify('+120 minutes +4 seconds')), $student, false, false));
        self::assertSame('Épreuve terminée : le dossier est figé.', ExamGate::refusal($this->lockAt($lucas, $start->modify('+120 minutes +5 seconds')), $student, false, false));
        self::assertSame('Épreuve terminée : le dossier est figé.', ExamGate::refusal($this->lockAt($lucas, $start->modify('+120 minutes +1 second')), $this->teacher, false, false), 'La marge n’est qu’au candidat.');
        // After: everybody reads.
        self::assertNull(ExamGate::refusal($this->lockAt($lucas, $start->modify('+3 hours')), $student, true, false));
        self::assertNull(ExamGate::refusal($this->lockAt($lucas, $start->modify('+3 hours')), $this->teacher, true, false));

        // A suspension holds the candidate's writes too.
        $this->entityManager()->persist(new ExamSuspension($session, $start->modify('+30 minutes'), 'Panne', $this->teacher));
        $this->entityManager()->flush();
        $this->entityManager()->refresh($session);
        self::assertSame('Épreuve suspendue par votre enseignant : rien ne s’enregistre pendant la suspension.', ExamGate::refusal($this->lockAt($lucas, $start->modify('+40 minutes')), $student, false, false));
    }

    public function testTheDossierIsTheCandidatesToWorkInWhileTheirTimeRunsAndNobodysAfter(): void
    {
        $session = $this->prepared(3);
        [$lucas] = $this->candidates($session);
        $dossier = $lucas->getDossier() ?? throw new \LogicException('Made.');
        $student = $lucas->getStudent();

        self::assertTrue($this->grants($student, $dossier, DossierVoter::EDIT), 'Avant le départ, rien ne change : la barrière fait attendre.');

        // Started a minute ago (the voter reads the real clock).
        $this->startAt($lucas, new \DateTimeImmutable('-1 minute'));
        self::assertTrue($this->grants($student, $dossier, DossierVoter::EDIT));
        self::assertTrue($this->grants($student, $dossier, DossierVoter::VIEW));
        self::assertFalse($this->grants($student, $dossier, DossierVoter::SET_DATE));

        // Started three hours ago: frozen, still read.
        $this->startAt($lucas, new \DateTimeImmutable('-3 hours'));
        self::assertFalse($this->grants($student, $dossier, DossierVoter::EDIT));
        self::assertTrue($this->grants($student, $dossier, DossierVoter::VIEW));
    }

    public function testTheHandInIsWrittenOnceAndRefusedAfterTheDeadline(): void
    {
        $session = $this->prepared(3);
        [$lucas, $chloe] = $this->candidates($session);
        $start = new \DateTimeImmutable(self::NOW);
        self::getContainer()->get(ExamSessions::class)->start($session, null, $this->teacher, $start);
        $candidates = self::getContainer()->get(ExamCandidates::class);

        $at = $start->modify('+107 minutes');
        $candidates->submit($lucas, $lucas->getStudent(), $at);
        self::assertEquals($at, $lucas->getSubmittedAt());
        self::assertSame(ExamCandidateState::Finished, ExamLocks::timeOf($lucas, $at)->state);
        $progress = self::getContainer()->get(MissionProgressRepository::class)->findOneFor($session->getAssignment(), $lucas->getDossier() ?? throw new \LogicException('Made.'));
        self::assertNotNull($progress?->getSubmittedAt());
        self::assertNull($progress->getRestorePoint(), 'Pas de point « Rendu » : le gel garde le dossier.');

        // The second tab.
        try {
            $candidates->submit($lucas, $lucas->getStudent(), $at->modify('+2 seconds'));
            self::fail('Un seul rendu.');
        } catch (ExamRefused $refused) {
            self::assertSame('Votre travail est déjà rendu : le dossier est figé.', $refused->getMessage());
        }
        // Chloé, after her deadline.
        try {
            $candidates->submit($chloe, $chloe->getStudent(), $start->modify('+121 minutes'));
            self::fail('Refusé après l’échéance.');
        } catch (ExamRefused $refused) {
            self::assertSame('Le temps est écoulé : le dossier est figé.', $refused->getMessage());
        }
        self::assertCount(1, array_filter(self::getContainer()->get(ExamEventRepository::class)->findBySession($session), static fn ($event): bool => ExamEventKind::Submitted === $event->getKind()));
        self::assertCount(1, $this->audit(AuditAction::ExamSubmitted));
    }

    public function testTheSettlementWritesEachEndOnceWithoutAWorker(): void
    {
        $session = $this->prepared(3);
        [$lucas, $chloe, $ines] = $this->candidates($session);
        $start = new \DateTimeImmutable(self::NOW);
        self::getContainer()->get(ExamSessions::class)->start($session, null, $this->teacher, $start);
        $settlements = self::getContainer()->get(ExamSettlements::class);

        // At 16 h 10, Lucas and Chloé are out of time; Inès (+ 33 %) has until 16 h 40.
        $at = $start->modify('+130 minutes');
        self::assertSame(2, $settlements->settle($session, $at));
        self::assertSame(0, $settlements->settle($session, $at), 'Écrit une fois.');
        self::assertNotNull($lucas->getSettledAt());
        self::assertNull($ines->getSettledAt());
        $timeUp = array_values(array_filter(self::getContainer()->get(ExamEventRepository::class)->findBySession($session), static fn ($event): bool => ExamEventKind::TimeUp === $event->getKind()));
        self::assertCount(2, $timeUp);
        self::assertEquals($start->modify('+120 minutes'), $timeUp[0]->getOccurredAt(), 'Daté de l’échéance, pas de son écriture.');
        $progress = self::getContainer()->get(MissionProgressRepository::class)->findOneFor($session->getAssignment(), $chloe->getDossier() ?? throw new \LogicException('Made.'));
        self::assertNotNull($progress?->getSubmittedAt());
        self::assertCount(2, $this->audit(AuditAction::ExamTimeUp));

        // The scheduled command writes Inès' end once her time is over (here: moved back by three hours).
        $this->startAt($ines, new \DateTimeImmutable('-3 hours'));
        $tester = new CommandTester(new Application(self::$kernel)->find('app:exam:settle'));
        self::assertSame(0, $tester->execute([]));
        $this->entityManager()->refresh($ines);
        self::assertNotNull($ines->getSettledAt());
    }

    /**
     * Two requests at once, each with its own entity manager - the second kernel is the other request,
     * on the same connection: the request that waited for the session's lock decides on the facts the
     * first one wrote, never on what it had loaded before (lot 6, review 6.5b).
     */
    public function testSimultaneousGesturesAreDecidedOnTheFactsTheOtherRequestWrote(): void
    {
        $session = $this->prepared(3);
        [$lucas, $chloe, $ines] = $this->candidates($session);
        $start = new \DateTimeImmutable(self::NOW);
        $other = new \App\Kernel('test', false);
        $other->boot();
        // The test container exists in the test environment only; PHPStan reads the dev one.
        $container = $other->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound
        \assert($container instanceof \Symfony\Component\DependencyInjection\ContainerInterface);
        $theirs = static function (ExamCandidate $candidate) use ($container): ExamCandidate {
            $found = $container->get(EntityManagerInterface::class)->find(ExamCandidate::class, $candidate->getId());
            \assert($found instanceof ExamCandidate);

            return $found;
        };
        $teacher = $container->get(EntityManagerInterface::class)->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('Saved.');
        // This request has read the session, its suspensions and each candidate's extensions.
        foreach ([$lucas, $chloe, $ines] as $candidate) {
            $candidate->getExtensionMinutes();
        }
        $session->suspensionSpans();

        // Double start: the other request started everybody at 14 h 00; this one, a second later, starts nobody.
        $container->get(ExamSessions::class)->start($theirs($lucas)->getSession(), null, $teacher, $start);
        try {
            self::getContainer()->get(ExamSessions::class)->start($session, null, $this->teacher, $start->modify('+1 second'));
            self::fail('Un seul départ.');
        } catch (ExamRefused $refused) {
            self::assertSame('Tous les candidats ont déjà commencé.', $refused->getMessage());
        }
        self::assertEquals($start, $lucas->getStartedAt());
        $kinds = static fn (ExamEventKind $kind): int => \count(array_filter(self::getContainer()->get(ExamEventRepository::class)->findBySession($session), static fn ($event): bool => $kind === $event->getKind()));
        self::assertSame(1, $kinds(ExamEventKind::Started));

        // Two hand-ins: Chloé's other tab handed in at 15 h 00; this one is told so.
        $theirChloe = $theirs($chloe);
        $container->get(ExamCandidates::class)->submit($theirChloe, $theirChloe->getStudent(), $start->modify('+60 minutes'));
        try {
            self::getContainer()->get(ExamCandidates::class)->submit($chloe, $chloe->getStudent(), $start->modify('+60 minutes +1 second'));
            self::fail('Un seul rendu.');
        } catch (ExamRefused $refused) {
            self::assertSame('Votre travail est déjà rendu : le dossier est figé.', $refused->getMessage());
        }
        self::assertSame(1, $kinds(ExamEventKind::Submitted));

        // Hand-in against an extension: 10 minutes given to Lucas at 15 h 59; he hands in at 16 h 05, inside them.
        $container->get(ExamSessions::class)->extend($theirs($lucas), 10, 'Panne de son poste', $teacher, $start->modify('+119 minutes'));
        self::getContainer()->get(ExamCandidates::class)->submit($lucas, $lucas->getStudent(), $start->modify('+125 minutes'));
        self::assertEquals($start->modify('+125 minutes'), $lucas->getSubmittedAt());

        // Hand-in against a suspension: the session suspended at 15 h 10; Inès' hand-in waits for the resumption.
        $container->get(ExamSessions::class)->suspend($theirs($ines)->getSession(), 'Alarme incendie', $teacher, $start->modify('+70 minutes'));
        try {
            self::getContainer()->get(ExamCandidates::class)->submit($ines, $ines->getStudent(), $start->modify('+71 minutes'));
            self::fail('Pas de rendu pendant une suspension.');
        } catch (ExamRefused $refused) {
            self::assertSame('L’épreuve est suspendue : vous rendrez votre travail à la reprise.', $refused->getMessage());
        }

        // Settlement against a suspension: resumed at 15 h 20 (Inès' end at 16 h 50), this request reads that;
        // the other suspends again at 16 h 45; the settlement at 16 h 55 writes no end for Inès.
        $container->get(ExamSessions::class)->resume($theirs($ines)->getSession(), $teacher, $start->modify('+80 minutes'));
        $this->entityManager()->clear();
        $session = $this->entityManager()->find(ExamSession::class, $session->getId()) ?? throw new \LogicException('Saved.');
        $session->suspensionSpans();
        foreach ($this->candidates($session) as $candidate) {
            $candidate->getExtensionMinutes();
        }
        $container->get(ExamSessions::class)->suspend($theirs($ines)->getSession(), 'Coupure de courant', $teacher, $start->modify('+165 minutes'));
        self::assertSame(0, self::getContainer()->get(ExamSettlements::class)->settle($session, $start->modify('+175 minutes')));
        self::assertSame(0, $kinds(ExamEventKind::TimeUp));
        $other->shutdown();
    }

    private function prepared(int $readyCopies): ExamSession
    {
        $plan = ExamPlan::of($this->schoolClass, $this->students, $this->mission, $this->teacher, new ExamChoices((int) $this->mission->getId(), 'mock', '', '120', '2026-12-10', '14:00', null, [], 'none', 'let_enter', '', []), new \DateTimeImmutable('2026-12-06 10:00'));
        $session = self::getContainer()->get(ExamSessions::class)->prepare($plan, $this->teacher, new \DateTimeImmutable('2026-12-06 10:00'), bin2hex(random_bytes(16)));
        $this->runAll($session->getDistribution(), $readyCopies);

        return $session;
    }

    /** @return list<ExamCandidate> */
    private function candidates(ExamSession $session): array
    {
        return self::getContainer()->get(ExamCandidateRepository::class)->findBySession($session);
    }

    private function runAll(Distribution $distribution, int $limit = 99): void
    {
        $ids = self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution);
        foreach (\array_slice($ids, 0, $limit) as $id) {
            self::assertTrue(self::getContainer()->get(DistributionRunner::class)->make($id, new \DateTimeImmutable('2026-12-06 10:01')));
        }
    }

    private function lockAt(ExamCandidate $candidate, \DateTimeImmutable $now): ExamLock
    {
        return new ExamLock($candidate, ExamLocks::timeOf($candidate, $now));
    }

    private function startAt(ExamCandidate $candidate, \DateTimeImmutable $at): void
    {
        new \ReflectionProperty(ExamCandidate::class, 'startedAt')->setValue($candidate, $at);
        $this->entityManager()->flush();
    }

    private function grants(User $user, Dossier $dossier, string $attribute): bool
    {
        $voter = self::getContainer()->get(DossierVoter::class);

        return VoterInterface::ACCESS_GRANTED === $voter->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), $dossier, [$attribute]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
