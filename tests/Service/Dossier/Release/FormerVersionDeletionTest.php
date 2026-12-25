<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Release;

use App\Command\Dossier\ReleaseDeleteFormerVersionsCommand;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Library\TemplateCardDraft;
use App\Service\Dossier\Library\TemplateCards;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Dossier\Library\TemplateDuplicator;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\DeliveredVersions;
use App\Service\Dossier\Release\FormerVersionDeletion;
use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\FormerVersions;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Source\DirectorySource;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Shared\Background\TransactionRetry;
use App\Service\Shared\ReleaseTasks;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\Shared\Storage\StorageGate;
use App\Tests\Support\LivesOnATemplate;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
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
    use LivesOnATemplate;

    protected function setUp(): void
    {
        self::bootKernel();
        // Step 9D.P's own ground: companies in their first version, whose trail does not say it (the next ones are TemplateReplacementTest's).
        self::getContainer()->set(DeliveredVersions::class, new DeliveredVersions([]));
        $this->open();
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
        $former = (int) ($installer->findTemplate() ?? $installer->installTemplate(DeliveredTemplates::ACTOR, $this->now))?->getId();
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

    /** The template as production had it, installed by Peyra before it marked what it installs; its id. */
    private function former(string $actor = DeliveredTemplates::ACTOR): int
    {
        $id = (int) $this->installer()->installAgain(false, $actor, $this->now)->getId();
        $this->unmark($id);

        return $id;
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
}
