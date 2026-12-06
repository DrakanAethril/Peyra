<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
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
use App\Enum\Dossier\DistributionCopyState;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamEventKind;
use App\Enum\Exam\ExamKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTool;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlan;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettings;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionRefused;
use App\Tests\Support\ReadsItsOwnTrail;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Preparing an exam session (lot 6, step 6.1a): a distribution of the mission's template - a fresh copy
 * for every candidate, even one who already holds a copy -, the mission given to it, the candidates and
 * their extra time, the journal; the same récapitulatif sent twice prepares one session; a mission on
 * Sage and an empty class are refused; the exam's distribution takes no other mission; its settings and
 * extra time change until the start; it is deleted before any start, never after.
 */
final class ExamSessionsTest extends KernelTestCase
{
    use SavesDossiers;
    use ReadsItsOwnTrail;

    private const string NOW = '2026-12-06 10:00';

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
        $this->schoolClass = new SchoolClass($year, 'BTS CG 2 épreuve', ClassLevel::Second, $at);
        $this->teacher = new User('uid:examinateur', 'prof.examinateur', 'Prof Examinateur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], $at);
        foreach ([$year, $this->schoolClass, $this->teacher] as $entity) {
            $entityManager->persist($entity);
        }
        foreach (['Bernard Lucas', 'Fabre Chloé', 'Morel Inès'] as $index => $name) {
            $student = new User('uid:candidat'.$index, 'candidat'.$index, $name, AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
            $entityManager->persist($student);
            $entityManager->persist(new Enrolment($student, $this->schoolClass, EnrolmentOrigin::Manual, $at, null));
            $this->students[] = $student;
        }
        $this->students[2]->setExtraTimePercent(33);
        $this->mission = new Mission($this->template, $this->teacher, 'Requêtes SQL sur le dossier', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, $at);
        $entityManager->persist($this->mission);
        $entityManager->flush();
    }

    public function testThePreparationMakesTheDistributionGivesTheMissionAndNamesTheCandidates(): void
    {
        // Lucas already holds a copy of the template: he gets a fresh one all the same.
        $earlier = DistributionPlan::of($this->template, $this->schoolClass, [$this->students[0]], [], new DistributionChoices([(int) $this->students[0]->getId()], DistributionMode::Individual, [], [], ''));
        $this->runAll(self::getContainer()->get(Distributions::class)->launch($earlier, $this->teacher, new \DateTimeImmutable(self::NOW)));

        $session = $this->prepare(str_repeat('a1', 16));

        self::assertSame(ExamKind::Mock, $session->getKind());
        self::assertSame('Requêtes SQL sur le dossier', $session->getTitle());
        self::assertSame(120, $session->getDurationMinutes());
        self::assertSame(AssistanceLevel::None, $session->getAssistanceLevel());
        self::assertSame(AccountingBehaviour::LetEnter, $session->getBehaviour());
        $distribution = $session->getDistribution();
        self::assertSame($this->teacher, $distribution->getAuthor());
        self::assertSame(DistributionMode::Individual, $distribution->getMode());
        self::assertSame('2026-03-15', $distribution->getStartDate()->format('Y-m-d'), 'La date de départ est celle du modèle.');
        self::assertSame($this->mission, $session->getAssignment()->getMission());
        self::assertSame('2026-12-10 23:59:59', $session->getAssignment()->getDueAt()->format('Y-m-d H:i:s'));

        $candidates = self::getContainer()->get(ExamCandidateRepository::class)->findBySession($session);
        self::assertSame(['Bernard Lucas', 'Fabre Chloé', 'Morel Inès'], array_map(static fn (ExamCandidate $candidate): string => $candidate->getStudent()->getDisplayName(), $candidates));
        self::assertSame([0, 0, 33], array_map(static fn (ExamCandidate $candidate): int => $candidate->getExtraTimePercent(), $candidates));
        self::assertCount(3, self::getContainer()->get(DistributionCopyRepository::class)->findByDistribution($distribution));

        $this->runAll($distribution);
        foreach (self::getContainer()->get(ExamCandidateRepository::class)->findBySession($session) as $candidate) {
            self::assertSame(DistributionCopyState::Ready, $candidate->getCopy()->getState());
            self::assertSame($candidate->getStudent(), $candidate->getDossier()?->getOwner());
        }
        $kinds = array_map(static fn ($event): ExamEventKind => $event->getKind(), self::getContainer()->get(ExamEventRepository::class)->findBySession($session));
        self::assertSame([ExamEventKind::Prepared, ExamEventKind::CopyReady, ExamEventKind::CopyReady, ExamEventKind::CopyReady], $kinds);
        self::assertCount(1, $this->audit(AuditAction::ExamPrepared));
    }

    public function testTheSameRécapitulatifSentTwicePreparesOneSession(): void
    {
        $first = $this->prepare(str_repeat('b2', 16));
        $again = $this->prepare(str_repeat('b2', 16));

        self::assertSame($first->getId(), $again->getId());
        self::assertCount(1, self::getContainer()->get(DistributionRepository::class)->findBy(['author' => $this->teacher]));
    }

    public function testAMissionOnSageAndAnEmptyClassAreRefused(): void
    {
        $this->mission->playOn(MissionTool::Sage);
        try {
            $this->prepare(str_repeat('c3', 16));
            self::fail('Une mission sur Sage ne sert pas de sujet.');
        } catch (ExamRefused $refused) {
            self::assertSame(ExamPlan::ON_SAGE, $refused->getMessage());
        }
        $this->mission->playOn(MissionTool::Peyra);

        $plan = ExamPlan::of($this->schoolClass, [], $this->mission, $this->teacher, $this->choices(), new \DateTimeImmutable(self::NOW));
        $this->expectException(ExamRefused::class);
        $this->expectExceptionMessage('Cette classe n’a aucun étudiant');
        self::getContainer()->get(ExamSessions::class)->prepare($plan, $this->teacher, new \DateTimeImmutable(self::NOW), str_repeat('d4', 16));
    }

    public function testTheExamsDistributionTakesNoOtherMission(): void
    {
        $session = $this->prepare(str_repeat('e5', 16));
        $other = new Mission($this->template, $this->teacher, 'Une autre', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, new \DateTimeImmutable(self::NOW));
        $this->entityManager()->persist($other);
        $this->entityManager()->flush();

        try {
            self::getContainer()->get(MissionAssignments::class)->give($other, $session->getDistribution(), new \DateTimeImmutable('2026-12-20'), $this->teacher, new \DateTimeImmutable(self::NOW));
            self::fail('La distribution d’une épreuve ne prend pas d’autre mission.');
        } catch (MissionRefused $refused) {
            self::assertSame('Cette distribution est celle d’une épreuve.', $refused->getMessage());
        }
    }

    public function testSettingsAndExtraTimeChangeUntilTheStartAndTheSessionGoesBeforeIt(): void
    {
        $sessions = self::getContainer()->get(ExamSessions::class);
        $session = $this->prepare(str_repeat('f6', 16));
        $candidates = self::getContainer()->get(ExamCandidateRepository::class)->findBySession($session);
        $now = new \DateTimeImmutable(self::NOW);

        $settings = $session->settings();
        self::assertFalse($sessions->update($session, $settings, $this->teacher, $now), 'Rien de changé, rien d’écrit.');
        $changed = new ExamSettings(ExamKind::Exam, 'E5 blanche', 90, $settings->scheduledAt, AssistanceLevel::Warnings, AccountingBehaviour::LetEnter, '', []);
        self::assertTrue($sessions->update($session, $changed, $this->teacher, $now));
        self::assertSame('E5 blanche', $session->getTitle());
        self::assertTrue($sessions->setExtraTime($candidates[0], 25, $this->teacher, $now));
        self::assertSame(25, $candidates[0]->getExtraTimePercent());

        // A candidate has started: everything is fixed.
        new \ReflectionProperty(ExamCandidate::class, 'startedAt')->setValue($candidates[1], $now);
        $this->entityManager()->flush();
        foreach ([
            fn () => $sessions->update($session, $settings, $this->teacher, $now),
            fn () => $sessions->setExtraTime($candidates[1], 10, $this->teacher, $now),
        ] as $gesture) {
            try {
                $gesture();
                self::fail('Refusé après le départ.');
            } catch (ExamRefused) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('L’épreuve a commencé : elle ne se supprime plus, ni ses dossiers, ni son journal.', $sessions->delete($session, 'E5 blanche', $this->teacher));

        new \ReflectionProperty(ExamCandidate::class, 'startedAt')->setValue($candidates[1], null);
        $this->entityManager()->flush();
        self::assertSame('Tapez « E5 blanche » pour supprimer cette épreuve.', $sessions->delete($session, 'E5', $this->teacher));
        $id = $session->getId();
        $distributionId = $session->getDistribution()->getId();
        self::assertNull($sessions->delete($session, 'E5 blanche', $this->teacher));
        $this->entityManager()->clear();
        self::assertNull(self::getContainer()->get(ExamSessionRepository::class)->find((int) $id));
        self::assertNull(self::getContainer()->get(DistributionRepository::class)->find((int) $distributionId));
        self::assertCount(1, $this->audit(AuditAction::ExamDeleted));
    }

    private function prepare(string $key): ExamSession
    {
        $plan = ExamPlan::of($this->schoolClass, $this->students, $this->mission, $this->teacher, $this->choices(), new \DateTimeImmutable(self::NOW));

        return self::getContainer()->get(ExamSessions::class)->prepare($plan, $this->teacher, new \DateTimeImmutable(self::NOW), $key);
    }

    private function choices(): ExamChoices
    {
        return new ExamChoices((int) $this->mission->getId(), 'mock', '', '120', '2026-12-10', '14:00', null, [], 'none', 'let_enter', 'calculatrice', ['journals']);
    }

    private function runAll(Distribution $distribution): void
    {
        foreach (self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            self::assertTrue(self::getContainer()->get(DistributionRunner::class)->make($id, new \DateTimeImmutable('2026-12-06 10:01')));
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
