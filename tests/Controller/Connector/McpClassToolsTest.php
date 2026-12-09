<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Exam\ExamKind;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Security\SignIn;
use App\Service\Connector\ConnectorSetting;
use App\Service\Dossier\DossierContext;
use App\Service\Exam\ExamSettings;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Follow\MissionFollowBoard;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The class follow-up through the connector (step 10.15, conception § 17.13.1): prof.durand distributes a dossier to
 * Lucas and Manon and gives them a mission with an answer key; Lucas posts the purchase FA-1 on 607000. `class_list`,
 * `class_get`, `class_activity` and `class_progress` read what the follow-up and the correction screens read - the same
 * figures -, students' names cross through `class_get` and `class_progress` alone, a colleague reads none of
 * prof.durand's distributions, and an exam is never read.
 */
final class McpClassToolsTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use CallsTheConnector;
    use SignsIn;

    private const string AT = '2026-12-09 10:00';

    public function testTheClassToolsReadWhatTheScreensRead(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        [$classId, $distributionId, $assignmentId, $lucasId] = $this->classAtWork();
        $container = $this->client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $names = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $names[] = $this->user($login)->getDisplayName();
        }
        $durandToken = $this->bearer = $this->tokenOf('prof.durand');

        $list = $this->tool('class_list');
        $listed = null;
        foreach ($list->list('classes') as $class) {
            if ($class->int('classId') === $classId) {
                $listed = $class;
            }
        }
        self::assertNotNull($listed);
        self::assertTrue($listed->bool('mine'));
        self::assertSame(2, $listed->int('students'));
        self::assertSame($distributionId, $listed->int('distributions.0.distributionId'));
        self::assertSame(2, $listed->int('distributions.0.copies.ready'));
        self::assertSame($assignmentId, $listed->int('missions.0.assignmentId'));

        $class = $this->tool('class_get', ['classId' => $classId]);
        self::assertSame($names, array_map(static fn ($student): string => $student->string('name'), $class->list('students')));

        $activity = $this->tool('class_activity', ['classId' => $classId]);
        self::assertSame(14, $activity->count('activeStudents'));
        $assignment = $entityManager->find(MissionAssignment::class, $assignmentId) ?? throw new \LogicException('Given.');
        $now = new \DateTimeImmutable();
        $view = $container->get(MissionFollowBoard::class)->read($assignment, $now);
        $board = $container->get(MissionCorrections::class)->read($assignment, $now);
        self::assertSame($view->count(), $activity->int('missions.0.copies'));
        foreach ($view->counts() as $state => $count) {
            self::assertSame($count, $activity->int('missions.0.states.'.$state), $state);
        }
        self::assertTrue($activity->bool('missions.0.hasAnswerKey'));
        self::assertSame($board->byError()[0]['text'], $activity->string('missions.0.frequentGaps.0.text'));
        self::assertSame($board->byError()[0]['count'], $activity->int('missions.0.frequentGaps.0.copies'));
        self::assertSame(['A1.5'], $activity->strings('missions.0.frequentGaps.0.activities'));
        self::assertTrue($this->toolFails('class_activity', ['classId' => $classId, 'from' => '2026-12-09', 'to' => '2026-12-01']));
        self::assertTrue($this->toolFails('class_activity', ['classId' => $classId, 'from' => '2026-01-01', 'to' => '2026-12-01']));
        self::assertTrue($this->toolFails('class_activity', []));

        $progress = $this->tool('class_progress', ['distributionId' => $distributionId]);
        self::assertSame($assignmentId, $progress->int('mission.assignmentId'));
        self::assertSame(2, $progress->int('total'));
        $gaps = [];
        foreach ($board->copies as $copy) {
            $gaps[$copy->name] = $copy->gapCount();
        }
        foreach ($progress->list('rows') as $i => $row) {
            self::assertSame($view->rows[$i]->state->value, $row->string('state'));
            self::assertSame(\count($view->rows[$i]->tasks), $row->int('tasks.total'));
        }
        self::assertContains($progress->string('rows.0.student.name'), $names);
        self::assertSame($this->tool('class_progress', ['assignmentId' => $assignmentId])->toArray(), $progress->toArray());

        $lucas = $this->tool('class_progress', ['distributionId' => $distributionId, 'studentId' => $lucasId]);
        self::assertSame($names[0], $lucas->string('copy.student.name'));
        self::assertContains('FA-1 : compte 607000 au lieu de 601000', array_map(static fn ($gap): string => $gap->string('text'), $lucas->list('copy.gapList')));
        self::assertSame(array_sum($gaps) > 0, $lucas->int('copy.gaps.total') > 0);
        self::assertTrue($this->toolFails('class_progress', ['distributionId' => $distributionId, 'studentId' => 999999]));

        // No name in the tools that carry none; never the answer key's entries.
        foreach ([$this->text($this->call('class_list')), $this->text($this->call('class_activity', ['classId' => $classId])), $this->text($this->call('class_activity', ['distributionId' => $distributionId]))] as $answer) {
            foreach ($names as $name) {
                self::assertStringNotContainsString($name, $answer);
            }
            self::assertStringNotContainsString('627000', $answer);
        }

        // A colleague reads the class, never prof.durand's distributions.
        $this->bearer = $this->tokenOf('prof.martin');
        self::assertFalse($this->toolFails('class_get', ['classId' => $classId]));
        self::assertSame(0, $this->tool('class_activity', ['classId' => $classId])->count('missions'));
        self::assertTrue($this->toolFails('class_progress', ['distributionId' => $distributionId]));
        self::assertTrue($this->toolFails('class_progress', ['assignmentId' => $assignmentId]));
        self::assertTrue($this->toolFails('class_activity', ['distributionId' => $distributionId]));
        self::assertTrue($this->toolFails('class_get', ['classId' => 999999]));

        // An exam is never read: its distribution and its mission are « introuvables ».
        $durand = $this->user('prof.durand');
        $assignment = $entityManager->find(MissionAssignment::class, $assignmentId) ?? throw new \LogicException('Given.');
        $settings = new ExamSettings(ExamKind::Mock, 'Épreuve blanche', 120, new \DateTimeImmutable('+4 days'), AssistanceLevel::None, AccountingBehaviour::LetEnter, '', []);
        $entityManager->persist(new ExamSession($assignment->getDistribution()->getSchoolClass(), $durand, $assignment->getMission(), $settings, $assignment->getDistribution(), $assignment, 'exam-key', new \DateTimeImmutable()));
        $entityManager->flush();
        $this->bearer = $durandToken;
        self::assertTrue($this->toolFails('class_progress', ['distributionId' => $distributionId]));
        self::assertTrue($this->toolFails('class_progress', ['assignmentId' => $assignmentId]));
        self::assertTrue($this->toolFails('class_activity', ['distributionId' => $distributionId]));
        self::assertSame(0, $this->tool('class_activity', ['classId' => $classId])->count('missions'));
    }

    /**
     * BTS CG 1 of the current year, prof.durand's; his distribution to Lucas and Manon, a mission with an answer key
     * given to it, Lucas's purchase on 607000.
     *
     * @return array{int, int, int, int} the class, the distribution, the mission given, Lucas
     */
    private function classAtWork(): array
    {
        $client = $this->client;
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin') ?? throw new \LogicException('Signed in.');
        [, $cg1] = $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        $students = [];
        foreach (['lucas.bernard', 'manon.chevalier'] as $login) {
            $this->submitLogin($client, $login);
            $students[] = (int) $this->account($client, $login)?->getId();
            $this->signOut($client);
        }
        $this->submitLogin($client, 'prof.durand');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($durand, $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();
        $template = $this->ledgerDossier();
        $client->getContainer()->get(DossierContext::class)->reset();
        $base = '/teacher/library/'.$template->getId().'/distribute';
        $crawler = $client->request('GET', $base.'/summary?'.http_build_query(['class' => $cg1->getId(), 'step' => 1, 'pick' => $students, 'mode' => 'individual']));
        $token = (string) $crawler->filter('form[action="'.$base.'"] input[name="_token"]')->attr('value');
        $launch = (string) $crawler->filter('form[action="'.$base.'"] input[name="launch"]')->attr('value');
        $client->request('POST', $base, ['_token' => $token, 'launch' => $launch, 'class' => $cg1->getId(), 'pick' => $students, 'mode' => 'individual']);
        self::assertResponseStatusCodeSame(303);

        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('Saved.');
        $distribution = $container->get(DistributionRepository::class)->findOneBy([], ['id' => 'DESC']) ?? throw new \LogicException('Distributed.');
        $dossiers = [];
        foreach ($container->get(DistributionCopyRepository::class)->findByDistribution($distribution) as $copy) {
            $dossiers[$copy->getStudent()?->getLogin() ?? ''] = $copy->getDossier() ?? throw new \LogicException('Copied.');
        }
        $now = new \DateTimeImmutable();
        $mission = $container->get(MissionSheet::class)->create($template, 'Mars', $durand, $now);
        $mission->aimAt(['A1.5']);
        $answerKeys = $container->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $durand, $now);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'ACH', '2026-03-12', 'FA-1', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
            $this->entry($copy, 'BQ', '2026-03-14', 'RLV-1', ['627000 D 12.50', '512000 C 12.50']);
        });
        $answerKeys->record($mission, $durand, $now);
        $given = (int) $container->get(MissionAssignments::class)->give($mission, $distribution, $now->modify('+1 week'), $durand, $now)->getId();
        $lucas = $dossiers['lucas.bernard'];
        $context->within($lucas, function () use ($lucas): void {
            $this->entry($lucas, 'ACH', '2026-03-12', 'FA-1', ['607000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });
        $context->reset();
        $this->signOut($client);
        $setter = $container->get(SignIn::class)->withoutPassword('prof.martin', null);
        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $setter, new \DateTimeImmutable(self::AT));
        $entityManager->flush();

        return [(int) $cg1->getId(), (int) $distribution->getId(), $given, $students[0]];
    }
}
