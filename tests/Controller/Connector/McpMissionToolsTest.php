<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Connector\ConnectorAccess;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Security\SignIn;
use App\Service\Connector\ConnectorSetting;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionSheet;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Distributing and giving missions through the connector (step 10.16a, conception § 17.13.2): prof.durand hands a
 * template out to Lucas and Manon - the récapitulatif first, then the distribution, the same one when the call is sent
 * again -, reads his missions and their answer keys, and gives the one whose answer key is recorded: the récapitulatif,
 * then the gift, refused the second time. A built mission (its setup, its due date) is BuiltMissionGiftTest's. No student's name crosses these tools; a mission
 * without a recorded answer key is not given this way, and a colleague reads none of prof.durand's missions.
 */
final class McpMissionToolsTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use CallsTheConnector;
    use SignsIn;

    private const string AT = '2026-12-09 10:00';

    public function testATemplateIsDistributedAndAMissionGiven(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        [$classId, $templateId, $students, $recorded, $draft] = $this->teacherWithAClass();
        $names = array_map(fn (string $login): string => $this->user($login)->getDisplayName(), ['lucas.bernard', 'manon.chevalier']);
        $this->bearer = $this->tokenOf('prof.durand');
        $answers = [];

        // The récapitulatif, then the distribution - the same one when the call comes again.
        $recap = $this->tool('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'dryRun' => true]);
        self::assertSame(2, $recap->int('dossiers'));
        self::assertSame('rien', $recap->string('written'));
        self::assertStringContainsString('2 dossiers seront créés', $recap->string('sentence'));
        $answers[] = $recap->toArray();
        self::assertTrue($this->toolFails('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'pick' => [999999], 'dryRun' => true]));
        self::assertTrue($this->toolFails('distribution_create', ['templateId' => $templateId, 'classId' => 999999, 'dryRun' => true]));
        self::assertTrue($this->toolFails('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'mode' => 'groups', 'groups' => [['members' => [['studentId' => $students[0]]]]], 'requestId' => 'groupe-seul-1']));
        $made = $this->tool('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'requestId' => 'premiere-distribution']);
        $distributionId = $made->int('distributionId');
        self::assertSame($distributionId, $this->tool('distribution_create', ['templateId' => $templateId, 'classId' => $classId, 'requestId' => 'premiere-distribution'])->int('distributionId'));
        $answers[] = $made->toArray();

        // The missions, their answer keys.
        $list = $this->tool('mission_list', ['templateId' => $templateId]);
        $states = [];
        foreach ($list->list('missions') as $row) {
            $states[$row->int('missionId')] = $row->string('answerKey');
        }
        ksort($states);
        self::assertSame([$recorded => 'reviewed', $draft => 'none'], $states);
        $mission = $this->tool('mission_get', ['missionId' => $recorded]);
        self::assertSame('Mars', $mission->string('mission.title'));
        self::assertSame(1, $mission->int('answerKey.entries'));
        self::assertSame('FA-1', $mission->string('answerKey.otherEntries.0.document'));
        self::assertSame('2707.00', $mission->string('answerKey.otherEntries.0.lines.0.debit'));
        $answers[] = $mission->toArray();

        // Given: never without a recorded answer key, nor without a due date (it is no built mission), once.
        foreach ($this->client->getContainer()->get(DistributionCopyRepository::class)->findPendingIds() as $id) {
            self::assertTrue($this->client->getContainer()->get(DistributionRunner::class)->make($id, new \DateTimeImmutable()));
        }
        self::assertTrue($this->toolFails('mission_assign', ['missionId' => $draft, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15', 'dryRun' => true]));
        self::assertTrue($this->toolFails('mission_assign', ['missionId' => $recorded, 'distributionId' => $distributionId, 'dryRun' => true]));
        $dry = $this->tool('mission_assign', ['missionId' => $recorded, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15T17:30', 'dryRun' => true]);
        self::assertSame([], $dry->toArray()['faults'] ?? null);
        self::assertSame(2, $dry->int('copies.ready'));
        $answers[] = $dry->toArray();
        $given = $this->tool('mission_assign', ['missionId' => $recorded, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15T17:30']);
        $assignment = $this->client->getContainer()->get(EntityManagerInterface::class)->find(MissionAssignment::class, $given->int('assignmentId')) ?? throw new \LogicException('Given.');
        self::assertSame('2027-01-15 17:30', $assignment->getDueAt()->format('Y-m-d H:i'));
        self::assertSame($distributionId, $assignment->getDistribution()->getId());
        self::assertTrue($this->toolFails('mission_assign', ['missionId' => $recorded, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15']));
        self::assertSame($distributionId, $this->tool('mission_get', ['missionId' => $recorded])->int('givenTo.0.distributionId'));

        // No name crosses these tools.
        $text = json_encode($answers, \JSON_UNESCAPED_UNICODE) ?: '';
        foreach ($names as $name) {
            self::assertStringNotContainsString($name, $text);
        }

        // A colleague reads none of prof.durand's missions nor gives to his distribution.
        $this->bearer = $this->tokenOf('prof.martin');
        self::assertTrue($this->toolFails('mission_get', ['missionId' => $recorded]));
        self::assertSame(0, $this->tool('mission_list')->count('missions'));
        self::assertTrue($this->toolFails('mission_assign', ['missionId' => $recorded, 'distributionId' => $distributionId, 'dueAt' => '2027-01-15', 'dryRun' => true]));
    }

    /**
     * BTS CG 1 of the current year with Lucas and Manon, prof.durand's; his template; a mission « Mars » with its answer
     * key recorded (the purchase FA-1), another without one.
     *
     * @return array{int, int, list<int>, int, int} the class, the template, the students, the two missions
     */
    private function teacherWithAClass(): array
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
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist(new TeacherClass($durand, $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
        $entityManager->flush();
        $template = $this->ledgerDossier();
        $context = $container->get(DossierContext::class);
        $context->reset();
        $durand = $entityManager->find(User::class, $durand->getId()) ?? throw new \LogicException('Signed in.');
        $template = $entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('Saved.');
        $now = new \DateTimeImmutable();
        $sheet = $container->get(MissionSheet::class);
        $mission = $sheet->create($template, 'Mars', $durand, $now);
        $draft = $sheet->create($template, 'Avril', $durand, $now);
        $answerKeys = $container->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $durand, $now);
        $context->within($copy, function () use ($copy): void {
            $this->entry($copy, 'ACH', '2026-03-12', 'FA-1', ['601000 D 2707', '445660 D 541.40', '401000/F0001 C 3248.40']);
        });
        $answerKeys->record($mission, $durand, $now);
        $context->reset();
        $this->signOut($client);
        $setter = $container->get(SignIn::class)->withoutPassword('prof.martin', null);
        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $setter, new \DateTimeImmutable(self::AT));
        $entityManager->flush();

        return [(int) $cg1->getId(), (int) $template->getId(), $students, (int) $mission->getId(), (int) $draft->getId()];
    }
}
