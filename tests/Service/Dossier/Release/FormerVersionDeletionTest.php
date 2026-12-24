<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Release;

use App\Command\Dossier\ReleaseDeleteFormerVersionsCommand;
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
use App\Repository\Mission\MissionRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Library\TemplateCardDraft;
use App\Service\Dossier\Library\TemplateCards;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Dossier\Library\TemplateDuplicator;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\FormerVersionDeletion;
use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\FormerVersions;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Source\DirectorySource;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Background\TransactionRetry;
use App\Service\Shared\ReleaseTasks;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\Shared\Storage\StorageGate;
use App\Tests\Support\FingerprintsRows;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

/**
 * The former version of a delivered template deleted with everything made from it (step 9D.P), on the trial case `mini`
 * standing for the demonstration. The present version is lived on first - handed out, a mission, an exam, copies -, the
 * base and the storage are read, then the former one is given the same life and deleted: every row and every file is as
 * it was read, the trail and the release's tasks aside.
 */
final class FormerVersionDeletionTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use FingerprintsRows;

    private const string TITLE = 'Mésange, à-nouveaux 2026';

    private \DateTimeImmutable $now;
    private int $teacher;
    private int $classId;
    /** @var list<int> */
    private array $students = [];

    protected function setUp(): void
    {
        self::bootKernel();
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

    public function testEverythingMadeFromTheFormerVersionGoesAndNothingElse(): void
    {
        $this->liveOn($this->present());
        [$rows, $files] = [$this->rows(), $this->files()];
        $former = $this->former();
        $this->liveOn($former);
        [$full, $fullFiles] = [$this->rows(), $this->files()];
        self::assertGreaterThan(\count($files), \count($fullFiles));

        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        $said = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        foreach ([
            'Modèle commun n° '.$former.' « '.self::TITLE.' »', 'Ma Mésange', 'Copie de ma copie', 'BTS CG 1, par Référent', 'épreuve « Partiel » (commencée)',
            '1 point de restauration', '1 archive à emporter', 'Mission n°', 'avec le dossier de son corrigé', 'Fichiers du stockage : '.(\count($fullFiles) - \count($files) - 1).', les archives à emporter en plus',
        ] as $expected) {
            self::assertStringContainsString($expected, $said);
        }
        self::assertMatchesRegularExpression('/Gardé pour un doute -+ Rien\./', $said);
        self::assertSame([$full, $fullFiles], [$this->rows(), $this->files()], 'Essai à blanc : rien n’est écrit.');

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $this->assertAsRead($rows, $files);
        self::assertTrue($this->deletion()->task()?->isDone());
        self::assertStringContainsString('ancienne version effacée (modèle n° '.$former, (string) $this->deletion()->task()->getReport());

        $done = $this->rows();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('déjà effacées', $tester->getDisplay());
        self::assertSame($done, $this->rows());
    }

    /** What step 12.4 left of a template somebody had changed: it keeps its title, the present one is « (version corrigée) ». */
    public function testAChangedFormerVersionGoesTooAndThePresentOneTakesItsTitleBack(): void
    {
        $former = $this->former();
        self::getContainer()->get(DossierDates::class)->move($this->dossier($former), new \DateTimeImmutable('2026-04-15'), $this->teacher(), $this->now);
        $present = $this->present();
        $this->manager()->getConnection()->executeStatement('UPDATE dossier SET library_title = ? WHERE id = ?', [self::TITLE.' (version corrigée)', $present]);
        $this->manager()->clear();

        self::assertStringContainsString('« '.self::TITLE.' », modifié depuis son installation', implode("\n", $this->lines()));
        $result = $this->deletion()->run($this->now);

        self::assertTrue($result['done']);
        self::assertStringContainsString('la version actuelle reprend ce titre', implode("\n", $result['lines']));
        self::assertSame([$present => self::TITLE], $this->titles());
    }

    public function testAFormerVersionAnAdministratorRenamedIsStillKnown(): void
    {
        $former = $this->former();
        $draft = TemplateCardDraft::of($this->dossier($former));
        $draft->title = 'Mésange, pour nos classes';
        self::assertTrue(self::getContainer()->get(TemplateCards::class)->save($this->dossier($former), $draft, $this->teacher()));
        $this->manager()->flush();
        $present = $this->present();

        self::assertTrue($this->deletion()->run($this->now)['done']);
        self::assertSame([$present => self::TITLE], $this->titles());
    }

    /** Deleted from the library by an administrator, the former version left behind what was made from it, without its name. */
    public function testWhatAFormerVersionAlreadyDeletedLeftGoes(): void
    {
        $this->liveOn($this->present());
        [$rows, $files] = [$this->rows(), $this->files()];
        $former = $this->former();
        $this->liveOn($former);
        $this->corrected('installée à côté');
        $this->deleteTemplate($former);
        self::assertNull($this->manager()->getRepository(Distribution::class)->findOneBy([], ['id' => 'DESC'])?->getTemplate());

        $result = $this->deletion()->run($this->now->modify('+1 hour'));

        self::assertStringContainsString('modèle déjà supprimé', implode("\n", $result['lines']));
        $this->assertAsRead($rows, $files);
    }

    /** Nothing says a deleted template was the former version - it may be the present one -: what it left is kept and named. */
    public function testWhatADeletedTemplateOfNoKnownVersionLeftIsKeptAndNamed(): void
    {
        $deleted = $this->former();
        $this->liveOn($deleted);
        $this->deleteTemplate($deleted);
        $this->present();
        [$rows, $files] = [$this->rows(), $this->files()];

        $result = $this->deletion()->run($this->now);

        self::assertTrue($result['done']);
        $said = implode("\n", $result['lines']);
        foreach (['aucune ancienne version', 'Distribution n° ', 'Mission n° ', 'Dossier d’étudiant n° ', '« Ma Mésange » : gardé, d’une version de « '.self::TITLE.' » supprimée depuis'] as $expected) {
            self::assertStringContainsString($expected, $said);
        }
        $this->assertAsRead($rows, $files);
    }

    /** A company always keeps a template: without the present version, the former one waits for it. */
    public function testWithoutThePresentVersionNothingIsDeleted(): void
    {
        $former = $this->former();
        $this->liveOn($former);
        [$rows, $files] = [$this->rows(), $this->files()];

        $tester = $this->tester();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Il reste à faire', $tester->getDisplay());
        $this->assertAsRead($rows, $files);
        self::assertFalse($this->deletion()->task()?->isDone());

        $present = $this->present();
        self::assertSame(0, $tester->execute([]));
        self::assertSame([$present => self::TITLE], $this->titles());
        self::assertTrue($this->deletion()->task()->isDone());
    }

    /** A teacher's template that came from nowhere, a common one of the same company Peyra did not install: both stay, the second named. */
    public function testATemplatePeyraDidNotInstallIsKept(): void
    {
        $present = $this->present();
        $somebodys = $this->former('app:autre');
        $own = self::getContainer()->get(TemplateDuplicator::class)->duplicate($this->dossier($somebodys), $this->teacher(), $this->now, 'La mienne');
        $this->manager()->flush();
        $ownId = $own->getId();

        $result = $this->deletion()->run($this->now);

        self::assertSame([
            self::TITLE.' : aucune ancienne version, rien à effacer',
            'Dossier modèle n° '.$somebodys.' « '.self::TITLE.' » : gardé, modèle commun de la même société que Peyra n’a pas installé',
        ], $result['lines']);
        self::assertSame([$present, $somebodys], array_keys($this->titles()));
        self::assertNotNull($this->manager()->find(Dossier::class, $ownId));
    }

    public function testAFreshLibraryHasNothingToDelete(): void
    {
        $this->present();
        $rows = $this->rows();

        self::assertSame(['done' => true, 'lines' => [self::TITLE.' : aucune ancienne version, rien à effacer']], $this->deletion()->run($this->now));
        self::assertSame([], $this->changedSince($rows));
    }

    /** One of its dossiers is being copied: the whole version stays, untouched, until the next run. */
    public function testAVersionThatCannotGoWholeStaysWhole(): void
    {
        $this->present();
        $this->liveOn($this->former());
        [$rows, $files] = [$this->rows(), $this->files()];
        $copies = self::getContainer()->get(DistributionCopyRepository::class)->findAll();
        $lock = self::getContainer()->get(LockFactory::class)->createLock(Distributions::lockName((int) end($copies)->getId()));
        self::assertTrue($lock->acquire());

        $tester = $this->tester();
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('en cours de copie', $tester->getDisplay());
        $this->assertAsRead($rows, $files);

        $lock->release();
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertCount(1, $this->titles());
        self::assertTrue($this->deletion()->task()?->isDone());
    }

    /** The rows are gone, the storage does not answer: the site has nothing to show of them, the files are the next run's. */
    public function testFilesTheStorageKeptGoAtTheNextRun(): void
    {
        $this->present();
        [$rows, $files] = [$this->rows(), $this->files()];
        $this->liveOn($this->former());
        $full = $this->files();
        $broken = self::createStub(FilesystemOperator::class);
        $broken->method('listContents')->willThrowException(new \RuntimeException('Le stockage ne répond pas.'));

        self::assertFalse($this->deletion($broken)->run($this->now)['done']);
        $this->assertAsRead($rows, $full);
        self::assertFalse($this->deletion()->task()?->isDone());

        self::assertTrue($this->deletion()->run($this->now)['done']);
        $this->assertAsRead($rows, $files);
        self::assertStringContainsString('ancienne version effacée', (string) $this->deletion()->task()->getReport());
    }

    public function testTwoRunsAtOnceAreOne(): void
    {
        $this->present();
        $this->former();
        $rows = $this->rows();
        $tester = $this->tester();
        $lock = self::getContainer()->get(LockFactory::class)->createLock('command:app:release:delete-former-versions');
        self::assertTrue($lock->acquire());

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('en cours', $tester->getDisplay());
        self::assertSame($rows, $this->rows());
    }

    /** Installed on the former version while the present one was missing, a common mission is on the present one before the former goes. */
    public function testACommonMissionOfTheFormerVersionIsMadeAgainOnThePresentOne(): void
    {
        $container = self::getContainer();
        $installer = $container->get(DemoInstaller::class);
        $former = $installer->findDelivered(false)?->getId() ?? (int) $installer->installTemplate(DeliveredTemplates::ACTOR, $this->now)?->getId();
        $this->unmark($former);
        $tasks = $container->get(ReleaseTasks::class);
        $cases = $container->get(DossierCases::class);
        foreach ([$container->get(DossierSource::class), ...array_map($cases->find(...), $cases->slugs())] as $source) {
            foreach (null === $source ? [] : $container->get(DeliveredMissions::class)->of($source) as $one) {
                if ('demo:mission' !== $one['key']) {
                    $tasks->finish($tasks->begin(ReleaseMissionInstall::TASK_PREFIX.$one['key'], $this->now), $this->now, 'essai');
                }
            }
        }
        self::assertCount(1, $container->get(ReleaseMissionInstall::class)->run($this->now)['installed']);
        $old = $container->get(MissionRepository::class)->findOneBy(['deliveredAs' => 'demo:mission'])?->getId();
        $this->manager()->clear();
        $present = $installer->installAgain(false, DeliveredTemplates::ACTOR, $this->now)->getId();
        $this->manager()->clear();
        $versions = new FormerVersions($container->get(ReleaseVersionInstall::class), $container->get(DeliveredTemplates::class), $tasks, $container->get(Connection::class));

        self::assertTrue($this->deletion(null, $versions)->run($this->now)['done']);

        $this->manager()->clear();
        $missions = $container->get(MissionRepository::class)->findCommon();
        self::assertCount(1, $missions);
        self::assertSame(['demo:mission', $present], [$missions[0]->getDeliveredAs(), $missions[0]->getTemplate()?->getId()]);
        self::assertNotSame($old, $missions[0]->getId());
        self::assertNull($this->manager()->find(Dossier::class, $former));
        self::assertTrue($tasks->find(ReleaseMissionInstall::TASK_PREFIX.'demo:mission')?->isDone());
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

    private function makeCopies(Distribution $distribution): void
    {
        foreach (self::getContainer()->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            self::getContainer()->get(DistributionRunner::class)->make($id, $this->now);
        }
        $this->manager()->clear();
    }

    /** The template as production had it, installed by Peyra before it marked what it installs; its id. */
    private function former(string $actor = DeliveredTemplates::ACTOR): int
    {
        $id = (int) $this->installer()->installAgain(false, $actor, $this->now)->getId();
        $this->unmark($id);

        return $id;
    }

    private function unmark(int $id): void
    {
        $this->manager()->getConnection()->executeStatement('UPDATE dossier SET delivered_as = NULL WHERE id = ?', [$id]);
        $this->manager()->clear();
    }

    private function present(): int
    {
        $marked = $this->installer()->findDelivered(false);
        self::assertNull($marked);
        $id = (int) $this->installer()->installAgain(false, DeliveredTemplates::ACTOR, $this->now)->getId();
        $this->manager()->clear();

        return $id;
    }

    /** The task of step 12.4, done after the former version was installed. */
    private function corrected(string $report): void
    {
        $tasks = self::getContainer()->get(ReleaseTasks::class);
        $at = $this->now->modify('+30 minutes');
        $tasks->finish($tasks->begin(ReleaseVersionInstall::TASK_PREFIX.'mini:first', $at), $at, $report);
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
        $root = \dirname(__DIR__, 4).'/var/test-storage'.(\is_string($token) ? $token : '');
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private function versions(): FormerVersions
    {
        $container = self::getContainer();
        $mini = new DirectorySource(\dirname(__DIR__, 3).'/Fixtures/Cases/mini');
        $install = new ReleaseVersionInstall($this->installer(), $mini, new DossierCases(\dirname(__DIR__, 3).'/Fixtures/Cases'), $container->get(DeliveredTemplates::class), $container->get(ReleaseCaseInstall::class), $container->get(ReleaseTasks::class), $this->manager(), []);

        return new FormerVersions($install, $container->get(DeliveredTemplates::class), $container->get(ReleaseTasks::class), $container->get(Connection::class));
    }

    private function deletion(?FilesystemOperator $storage = null, ?FormerVersions $versions = null): FormerVersionDeletion
    {
        $container = self::getContainer();
        $gate = $container->get(StorageGate::class);
        $eraser = null === $storage ? $container->get(DossierEraser::class) : new DossierEraser($container->get(CopyPlan::class), $container->get(Connection::class), $this->manager(), new DossierFiles($storage, $gate), $container->get(ExamLocks::class));

        return new FormerVersionDeletion(
            $versions ?? $this->versions(), $container->get(ReleaseMissionInstall::class), $container->get(ReleaseTasks::class), $container->get(ExamLocks::class), $container->get(ExamSessions::class),
            $container->get(ExamSessionRepository::class), $container->get(Distributions::class), $eraser, $container->get(MissionEraser::class), $container->get(MissionRepository::class),
            $container->get(TemplateDeletion::class), $container->get(DossierRepository::class), $container->get(AuditTrail::class), $gate, $container->get(TransactionRetry::class),
            $container->get(Connection::class), $this->manager(), new NullLogger(),
        );
    }

    private function tester(): CommandTester
    {
        $command = new ReleaseDeleteFormerVersionsCommand($this->deletion(), $this->versions(), self::getContainer()->get(FormerVersionInventory::class), new MockClock($this->now), new NullLogger());
        $command->setSharedLockFactory(self::getContainer()->get(LockFactory::class));

        return new CommandTester($command);
    }

    /** @return list<string> */
    private function lines(): array
    {
        return self::getContainer()->get(FormerVersionInventory::class)->lines($this->versions()->read()[0]);
    }

    private function installer(): DemoInstaller
    {
        return self::getContainer()->get(DemoInstaller::class)->from(new DirectorySource(\dirname(__DIR__, 3).'/Fixtures/Cases/mini'));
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
