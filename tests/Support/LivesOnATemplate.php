<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\DossierKind;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Dossier\Library\TemplateDuplicator;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Source\DirectorySource;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * A class at work on a template of the trial case `mini`, then every row and every file read again: what the release tasks
 * that delete a version of it (steps 9D.P and 14.3) must take, and must leave.
 */
trait LivesOnATemplate
{
    use ClockSensitiveTrait;
    use FingerprintsRows;

    private const string TITLE = 'Mésange, à-nouveaux 2026';

    private \DateTimeImmutable $now;
    private int $teacher;
    private int $classId;
    /** @var list<int> */
    private array $students = [];

    /** A teacher, a class of two, the regulatory values, on the day of the test. */
    private function open(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-24 10:00');
        // The trail reads the clock: what it dates and what the test does are of the same day.
        self::mockTime($this->now);
        $manager = $this->manager();
        $teacher = new User('uid:referent', 'referent', 'Référent', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), new \DateTimeImmutable('2026-09-01'));
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 1', ClassLevel::First, new \DateTimeImmutable('2026-09-01'));
        array_map($manager->persist(...), [$teacher, $year, $class]);
        foreach (['ines', 'lucas'] as $login) {
            $student = new User('uid:'.$login, $login, ucfirst($login), AccountKind::Student, EntryBasis::StudentGroup, ['student'], new \DateTimeImmutable('2026-01-01'));
            $manager->persist($student);
            $manager->persist(new Enrolment($student, $class, EnrolmentOrigin::Manual, $this->now, $teacher));
            $manager->flush();
            $this->students[] = (int) $student->getId();
        }
        $this->teacher = (int) $teacher->getId();
        $this->classId = (int) $class->getId();
        self::getContainer()->get(RegulatorySync::class)->run($this->now);
        $manager->clear();
    }

    /** A class works on it: a distribution, a mission given and its answer key, a restore point, an archive, an exam started and unfrozen, copies of the template. */
    private function liveOn(int $template): void
    {
        $container = self::getContainer();
        $container->get(DossierFiles::class)->storeContents($template, 'pieces', 'pdf', 'pièce');
        $duplicator = $container->get(TemplateDuplicator::class);
        $copy = $duplicator->duplicate($this->dossier($template), $this->teacher(), $this->now, 'Ma Mésange');
        $this->manager()->flush();
        $duplicator->duplicate($this->dossier((int) $copy->getId()), $this->teacher(), $this->now, 'Copie de ma copie');
        $this->manager()->flush();

        $mission = $container->get(MissionSheet::class)->create($this->dossier($template), 'Ma mission', $this->teacher(), $this->now);
        $container->get(MissionSheet::class)->describe($mission, 'Ma mission', 'Enregistrez les factures.', ['accounting'], $this->teacher());
        $container->get(AnswerKeys::class)->play($mission, $this->teacher(), $this->now);
        $missionId = (int) $mission->getId();
        foreach ([$template, (int) $copy->getId()] as $given) {
            $distribution = $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($this->dossier($given), $this->schoolClass(), DistributionChoices::first()), $this->teacher(), $this->now);
            $this->makeCopies($distribution);
            if ($given === $template) {
                $container->get(MissionAssignments::class)->give($this->mission($missionId), $this->manager()->find(Distribution::class, $distribution->getId()) ?? $distribution, $this->now->modify('+7 days'), $this->teacher(), $this->now);
            }
        }
        $student = $this->manager()->getRepository(Dossier::class)->findOneBy(['kind' => DossierKind::Student], ['id' => 'DESC']) ?? throw new \LogicException('Made.');
        $points = $container->get(RestorePoints::class);
        $point = $points->create($student, 'Avant', RestorePointOrigin::Manual, $this->teacher(), $this->now);
        $this->manager()->flush();
        $points->prepare($point, $this->now);
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, 'archive');
        $key = $container->get(DossierFiles::class)->storeArchive((int) $student->getId(), $path);
        unlink($path);
        $this->manager()->getConnection()->insert('dossier_take_away', ['dossier_id' => $student->getId(), 'person_id' => $this->teacher, 'state' => 'ready', 'token' => bin2hex(random_bytes(16)), 'requested_at' => '2026-12-24 10:00:00', 'attempts' => 1, 'files_done' => 0, 'files_total' => 0, 'missing_files' => 0, 'dossier_date' => '2026-03-31', 'file_key' => $key]);

        $students = array_map(fn (int $id): User => $this->manager()->find(User::class, $id) ?? throw new \LogicException('Saved.'), $this->students);
        $choices = new ExamChoices($missionId, 'mock', 'Partiel', '120', '2026-12-27', '14:00', null, [], 'none', 'let_enter', '', []);
        $session = $container->get(ExamSessions::class)->prepare(ExamPlan::of($this->schoolClass(), $students, $this->mission($missionId), $this->teacher(), $choices, $this->now), $this->teacher(), $this->now, bin2hex(random_bytes(16)));
        $this->makeCopies($session->getDistribution());
        $session = $container->get(ExamSessionRepository::class)->find($session->getId()) ?? throw new \LogicException('Prepared.');
        $container->get(ExamSessions::class)->start($session, null, $this->teacher(), $this->now);
        $candidate = $container->get(ExamCandidateRepository::class)->findBySession($session)[0];
        $container->get(ExamCandidates::class)->submit($candidate, $candidate->getStudent(), $this->now->modify('+1 hour'));
        $container->get(ExamSessions::class)->unfreeze($candidate, 'Correction en classe', $this->teacher(), $this->now->modify('+2 hours'));
        $this->manager()->clear();
        $container->get(ExamLocks::class)->reset();
    }

    /** As an earlier release installed it: under that key, or none before step 12.4, its history silent about the version (step 14.3). */
    private function unmark(int $id, ?string $key = null): void
    {
        $connection = $this->manager()->getConnection();
        $connection->executeStatement('UPDATE dossier SET delivered_as = ? WHERE id = ?', [$key, $id]);
        $connection->executeStatement("UPDATE audit_event SET details = JSON_REMOVE(details, '$.delivered') WHERE dossier_id = ? AND action = 'dossier.created'", [$id]);
        $this->manager()->clear();
    }

    private function makeCopies(Distribution $distribution): void
    {
        foreach (self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            self::getContainer()->get(DistributionRunner::class)->make($id, $this->now);
        }
        $this->manager()->clear();
    }

    private function deleteTemplate(int $id): void
    {
        $template = $this->dossier($id);
        self::assertNull(self::getContainer()->get(TemplateDeletion::class)->delete($template, $template->getLibraryTitle(), $this->teacher()));
        $this->manager()->clear();
    }

    /**
     * Every row and every file as they were read, and no other: but the trail, which outlives its dossiers, and the release's tasks.
     *
     * @param array<string, array<int|string, string>> $rows
     * @param list<string>                             $files
     */
    private function assertAsRead(array $rows, array $files): void
    {
        $this->manager()->clear();
        $after = $this->rows();
        unset($rows['audit_event'], $after['audit_event'], $rows['release_task'], $after['release_task']);
        self::assertSame($rows, $after);
        self::assertSame($files, $this->files());
    }

    /** @return list<string> */
    private function files(): array
    {
        $token = getenv('TEST_TOKEN');
        $root = \dirname(__DIR__, 2).'/var/test-storage'.(\is_string($token) ? $token : '');
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private function installer(): DemoInstaller
    {
        return self::getContainer()->get(DemoInstaller::class)->from(new DirectorySource(\dirname(__DIR__).'/Fixtures/Cases/mini'));
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function dossier(int $id): Dossier
    {
        return $this->manager()->find(Dossier::class, $id) ?? throw new \LogicException('Saved.');
    }

    private function mission(int $id): Mission
    {
        return $this->manager()->find(Mission::class, $id) ?? throw new \LogicException('Saved.');
    }

    private function schoolClass(): SchoolClass
    {
        return $this->manager()->find(SchoolClass::class, $this->classId) ?? throw new \LogicException('Saved.');
    }

    private function teacher(): User
    {
        return $this->manager()->find(User::class, $this->teacher) ?? throw new \LogicException('Saved.');
    }

    /** @return array<int, string> the common library's titles of the company, by number */
    private function titles(): array
    {
        $this->manager()->clear();
        $titles = [];
        foreach (self::getContainer()->get(DossierRepository::class)->findCommonTemplates() as $one) {
            if (str_starts_with($one->getLibraryTitle(), 'Mésange')) {
                $titles[(int) $one->getId()] = $one->getLibraryTitle();
            }
        }

        return $titles;
    }
}
