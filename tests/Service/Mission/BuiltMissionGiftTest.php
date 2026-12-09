<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Dossier\Build\Check\DossierBuildCheck;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Mission\Correction\BuiltMissionChecks;
use App\Service\Mission\Correction\MissionStarts;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionRefused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The gift of a mission written in `peyra-dossier/1` (lot 10, step 10.16a, A-VERIFIER 10.9 and 10.10a): its answer key
 * starts from the template carried to the mission's date, its `setup` played - the line « Missions » of the automatic
 * check rehearses that gift on the template and is green; given to a distribution, each dossier is carried to that date
 * and finds the setup played, the very state its answer key started from; the gift proposes the mission's `due_days`.
 */
final class BuiltMissionGiftTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:donneur', 'donneur', 'Donneur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    public function testTheSetupIsCheckedOnTheTemplateAndPlayedInEachDossierGiven(): void
    {
        $build = $this->mini();
        $chunk = $this->add($build, $this->missionWithSetup());
        $missionId = $chunk->getMissions()['mars'] ?? throw new \LogicException('The mission is installed.');
        $mission = $this->mission($missionId);
        self::assertSame(7, $mission->getBuiltDueDays());
        self::assertNotNull($mission->getBuilt());

        // The check: green, its line « Missions » included, the template left as it was.
        $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
        $this->advance($build);
        $date = $this->template($build)->getDossierDate();
        self::assertTrue(self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT)));
        $check = $this->build($build)->getLastCheck() ?? [];
        $lines = [];
        foreach (\is_array($check['lines'] ?? null) ? $check['lines'] : [] as $row) {
            if (\is_array($row) && \is_string($row['code'] ?? null)) {
                $lines[$row['code']] = $row['faults'] ?? null;
            }
        }
        self::assertSame([], $lines[DossierBuildCheck::MISSIONS] ?? null, json_encode($check, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) ?: '');
        self::assertSame(DossierBuildState::ToReview, $this->build($build)->getState(), json_encode($check, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) ?: '');
        self::assertEquals($date, $this->template($build)->getDossierDate());
        $this->builds()->publish($this->teacher(), $this->build($build), true, true, 12, new \DateTimeImmutable(self::AT));

        // The gift: each dossier at the mission's date, the setup's entry there, the answer key's starting state.
        $distribution = $this->distribute($this->template($build));
        $baseline = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($this->mission($missionId))?->getBaseline() ?? [];
        self::getContainer()->get(MissionAssignments::class)->give($this->mission($missionId), $this->distribution($distribution), new \DateTimeImmutable('2026-12-16 18:00'), $this->teacher(), new \DateTimeImmutable(self::AT));
        $this->entityManager->clear();
        $copies = self::getContainer()->get(DistributionCopyRepository::class)->findByDistribution($this->distribution($distribution));
        self::assertCount(2, $copies);
        foreach ($copies as $copy) {
            $dossier = $copy->getDossier() ?? throw new \LogicException('A dossier.');
            self::assertSame('2026-03-06', $dossier->getDossierDate()->format('Y-m-d'));
            self::assertSame([0, 0], BuiltMissionChecks::difference($baseline, self::getContainer()->get(MissionStarts::class)->entryFingerprints($dossier)));
        }
        // The setup wrote something: the template, which did not move, is not that state.
        self::assertEquals($date, $this->template($build)->getDossierDate());
        self::assertSame([1, 0], BuiltMissionChecks::difference($baseline, self::getContainer()->get(MissionStarts::class)->entryFingerprints($this->template($build))));

        // Given once: a second gift to the same distribution is refused, nothing played again.
        try {
            self::getContainer()->get(MissionAssignments::class)->give($this->mission($missionId), $this->distribution($distribution), new \DateTimeImmutable('2026-12-16 18:00'), $this->teacher(), new \DateTimeImmutable(self::AT));
            self::fail('Une mission ne se donne qu’une fois à une distribution.');
        } catch (MissionRefused $refused) {
            self::assertSame('La mission est déjà donnée à cette distribution.', $refused->errors['distribution'] ?? null);
        }
    }

    /** `mini`'s mission whose setup posts the mill's second invoice: the student starts with it posted. */
    private function missionWithSetup(): string
    {
        $document = json_decode($this->json('missions'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $missions = $document['missions'] ?? null;
        self::assertIsArray($missions);
        $first = $missions[0] ?? null;
        self::assertIsArray($first);
        $first['setup'] = [['gesture' => 'process_pieces', 'pieces' => [['supplier' => 'F0001', 'number' => 'MV-26-0034', 'accounts' => ['601100']]]]];
        $first['answer'] = [['gesture' => 'process_pieces', 'pieces' => [
            ['supplier' => 'F0001', 'number' => 'MV-26-0031', 'accounts' => ['601100']],
            ['supplier' => 'F0001', 'number' => 'MV-26-0031', 'set_aside' => true],
        ]]];
        $missions[0] = $first;
        $document['missions'] = $missions;

        return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /** The distribution's id, its two dossiers made. */
    private function distribute(Dossier $template): int
    {
        $at = new \DateTimeImmutable(self::AT);
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 1', ClassLevel::First, $at);
        $teacher = $this->teacher();
        foreach ([$year, $class, new TeacherClass($teacher, $class, $at, null)] as $entity) {
            $this->entityManager->persist($entity);
        }
        foreach (['Bernard Lucas', 'Morel Inès'] as $index => $name) {
            $student = new User('uid:donne'.$index, 'donne'.$index, $name, AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
            $this->entityManager->persist($student);
            $this->entityManager->persist(new Enrolment($student, $class, EnrolmentOrigin::Manual, $at, null));
        }
        $this->entityManager->flush();
        $plan = self::getContainer()->get(DistributionPlanner::class)->plan($template, $class, DistributionChoices::first());
        $distribution = self::getContainer()->get(Distributions::class)->launch($plan, $teacher, $at);
        foreach (self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            self::assertTrue(self::getContainer()->get(DistributionRunner::class)->make($id, $at));
        }

        return (int) $distribution->getId();
    }

    private function mini(): DossierBuild
    {
        $build = $this->builds()->create($this->teacher(), $this->json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $this->add($build, $this->json($chunk));
        }

        return $build;
    }

    private function add(DossierBuild $build, string $json): DossierBuildChunk
    {
        $chunk = $this->builds()->add($this->teacher(), $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        $installed = self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($this->build($build))[$chunk->getRank() - 1];
        self::assertSame(DossierBuildChunkState::Installed, $installed->getState(), (string) $installed->getFailure());

        return $installed;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function teacher(): User
    {
        return $this->teacher = $this->entityManager->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('The teacher is there.');
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    private function mission(int $id): Mission
    {
        return $this->entityManager->find(Mission::class, $id) ?? throw new \LogicException('The mission.');
    }

    private function distribution(int $id): Distribution
    {
        return $this->entityManager->find(Distribution::class, $id) ?? throw new \LogicException('The distribution.');
    }

    private function json(string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/Build/mini/'.$chunk.'.json');
    }
}
