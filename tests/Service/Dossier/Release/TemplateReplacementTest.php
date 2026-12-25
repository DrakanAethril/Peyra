<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Release;

use App\Command\Dossier\ReleaseReplaceTemplatesCommand;
use App\Entity\Dossier\Dossier;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\DeliveredVersions;
use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Release\TemplateReplacement;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Shared\ReleaseTasks;
use App\Service\Shared\Storage\DossierFiles;
use App\Tests\Support\LivesOnATemplate;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

/**
 * A delivered template replaced by its next version (step 14.3), on the trial case `mini` said to be in its second: the new
 * one under the same title, the common missions made again on it, the former one gone with everything made from it, every
 * other row and file as it was - the ten templates of the test base among them.
 */
final class TemplateReplacementTest extends KernelTestCase
{
    use LivesOnATemplate;

    protected function setUp(): void
    {
        self::boot('mini');
        $this->open();
    }

    /** The release replaces that company's templates, `mini` being the only case shipped. */
    private static function boot(string $replaced): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(DeliveredVersions::class, new DeliveredVersions([$replaced => 2]));
        self::getContainer()->set(DossierCases::class, new DossierCases(\dirname(__DIR__, 3).'/Fixtures/Cases'));
    }

    /** @return iterable<string, array{?string}> the key production's former version bears */
    public static function formerKeys(): iterable
    {
        yield 'la clé de la première version' => ['mini:first'];
        yield 'aucune, installé avant les clés' => [null];
    }

    #[DataProvider('formerKeys')]
    public function testTheFormerVersionIsReplacedWithEverythingMadeFromItAndNothingElse(?string $key): void
    {
        // What a present version left, deleted since by an administrator: its history says which one it was.
        $deleted = (int) $this->installer()->installAgain(false, DeliveredTemplates::ACTOR, $this->now)->getId();
        $this->liveOn($deleted);
        $this->deleteTemplate($deleted);
        [$rows, $files] = [$this->rows(), $this->files()];
        $former = $this->former($key);
        $this->liveOn($former);
        [$full, $fullFiles] = [$this->rows(), $this->files()];

        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        $said = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        foreach (['La nouvelle version est installée d’abord', 'Modèle commun n° '.$former.' « '.self::TITLE.' »', 'Ma Mésange', 'épreuve « Partiel » (commencée)', 'Essai à blanc'] as $expected) {
            self::assertStringContainsString($expected, $said);
        }
        self::assertMatchesRegularExpression('/Gardé pour un doute -+ Rien\./', $said);
        self::assertSame([$full, $fullFiles], [$this->rows(), $this->files()], 'Essai à blanc : rien n’est écrit.');

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $present = $this->installer()->findDelivered(false) ?? throw new \LogicException('Installed.');
        self::assertSame([(int) $present->getId() => self::TITLE], $this->titles());
        self::assertGreaterThan($former, $present->getId());
        self::assertSame('mini:first:2', $present->getDeliveredAs());

        // Done: a second run changes nothing, a present version deleted since is not brought back; without it, all is as it was.
        $done = $this->rows();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('déjà remplacés', $tester->getDisplay());
        self::assertSame($done, $this->rows());
        self::getContainer()->get(DossierEraser::class)->deleteDossier($this->dossier((int) $present->getId()));
        $tester->execute([]);
        self::assertSame([], $this->titles());
        $this->assertAsRead($rows, $files);
    }

    /** Stopped once the new version is there: the two are told apart by their keys, and nothing is installed twice. */
    public function testARunStoppedBetweenTheTwoIsTakenUpAgain(): void
    {
        $former = $this->former('mini:first');
        self::getContainer()->get(ReleaseVersionInstall::class)->replacing(['mini'])->run($this->now);
        self::getContainer()->get(ReleaseTasks::class)->forget(ReleaseVersionInstall::REPLACEMENT_PREFIX.'mini:first:2'); // killed before it could say so
        $present = (int) $this->installer()->findDelivered(false)?->getId();
        self::assertCount(2, $this->titles());

        self::assertTrue($this->replacement()->run($this->now)['done']);
        self::assertSame([$present => self::TITLE], $this->titles());
        self::assertNull($this->manager()->find(Dossier::class, $former));
    }

    /** Killed while it wrote, an installation leaves files under a number no dossier has: the next run deletes those, never older ones. */
    public function testTheFilesOfAKilledInstallationGoAtTheNextRun(): void
    {
        $this->former('mini:first');
        // A value this version brings, which a template may need: it is in the base before the first one is installed.
        $this->manager()->getConnection()->executeStatement("DELETE FROM regulatory_value WHERE value_key = 'social.withholding_tax.short_contract_allowance'");
        $last = $this->manager()->getConnection()->fetchOne('SELECT MAX(id) FROM dossier');
        self::assertIsNumeric($last);
        $tasks = self::getContainer()->get(ReleaseTasks::class);
        $tasks->finish($tasks->begin(TemplateReplacement::START_TASK, $this->now), $this->now, (string) $last);
        $storage = self::getContainer()->get(DossierFiles::class);
        $killed = $storage->storeContents((int) $last + 1000, 'pieces', 'pdf', 'pièce');
        $older = $storage->storeContents((int) $last - 1, 'pieces', 'pdf', 'pièce');
        $this->manager()->getConnection()->executeStatement('DELETE FROM release_task WHERE name = ?', [TemplateReplacement::TASK]);

        self::assertTrue($this->replacement()->run($this->now)['done']);

        self::assertFalse($storage->exists((int) $last + 1000, $killed));
        self::assertNotFalse($this->manager()->getConnection()->fetchOne("SELECT id FROM regulatory_value WHERE value_key = 'social.withholding_tax.short_contract_allowance' LIMIT 1"));
        self::assertTrue($storage->exists((int) $last - 1, $older));
        $storage->deleteKeys((int) $last - 1, [$older]);
    }

    /** The site is open: what a teacher launches on the former version while it is being deleted goes too, in the same run. */
    public function testADistributionLaunchedWhileTheFormerVersionGoesIsNotLeftBehind(): void
    {
        $former = $this->former('mini:first');
        $container = self::getContainer();
        $late = (int) $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($this->dossier($former), $this->schoolClass(), DistributionChoices::first()), $this->teacher(), $this->now)->getId();
        $connection = $this->manager()->getConnection();
        $row = $connection->fetchAssociative('SELECT * FROM distribution WHERE id = ?', [$late]);
        self::assertIsArray($row);
        $connection->executeStatement('DELETE FROM distribution_copy WHERE distribution_id = ?', [$late]);
        $connection->executeStatement('DELETE FROM distribution WHERE id = ?', [$late]);
        $this->manager()->clear();
        // Written by another request once the deletion had read the library: the template goes, and the base forgets the link.
        $launch = new class($connection, $former, ['template_id' => null] + $row) {
            public bool $done = false;

            /** @param array<string, mixed> $row */
            public function __construct(private readonly Connection $connection, private readonly int $former, private readonly array $row)
            {
            }

            public function onClear(): void
            {
                if (!$this->done && false === $this->connection->fetchOne('SELECT id FROM dossier WHERE id = ?', [$this->former])) {
                    $this->done = true;
                    $this->connection->insert('distribution', $this->row);
                }
            }
        };
        $this->manager()->getEventManager()->addEventListener(Events::onClear, $launch);
        try {
            $result = $this->replacement()->run($this->now);
        } finally {
            $this->manager()->getEventManager()->removeEventListener(Events::onClear, $launch);
        }

        self::assertTrue($launch->done);
        self::assertTrue($result['done']);
        self::assertFalse($connection->fetchOne('SELECT id FROM distribution WHERE id = ?', [$late]));
    }

    /** On the demonstration of the test base: its common mission is made again on the new version, once, before the former goes. */
    public function testTheCommonMissionsAreMadeAgainOnTheNewVersion(): void
    {
        self::boot('demo');
        $container = self::getContainer();
        $installer = $container->get(DemoInstaller::class);
        $tasks = $container->get(ReleaseTasks::class);
        foreach ($container->get(DeliveredMissions::class)->of($container->get(DossierSource::class)) as $one) {
            if ('demo:mission' !== $one['key']) {
                $tasks->finish($tasks->begin(ReleaseMissionInstall::TASK_PREFIX.$one['key'], $this->now), $this->now, 'essai');
            }
        }
        // The other template of the company is not this test's.
        $tasks->finish($tasks->begin(ReleaseVersionInstall::REPLACEMENT_PREFIX.'demo:year:2', $this->now), $this->now, 'essai');
        $former = (int) $installer->findTemplate()?->getId();
        $connection = $this->manager()->getConnection();
        // The test base is prepared with the present versions: the demonstration's are said to be the former ones.
        $connection->executeStatement("UPDATE dossier SET delivered_as = 'demo:first:2' WHERE id = ?", [$former]);
        $connection->executeStatement("UPDATE dossier SET delivered_as = 'demo:year' WHERE id = ?", [$installer->findYearTemplate()?->getId()]);
        self::assertCount(1, $container->get(ReleaseMissionInstall::class)->run($this->now)['installed']);
        $connection->executeStatement("UPDATE dossier SET delivered_as = 'demo:first' WHERE id = ?", [$former]);
        $this->manager()->clear();
        $old = $container->get(MissionRepository::class)->findOneBy(['deliveredAs' => 'demo:mission'])?->getId();

        $result = $this->replacement()->run($this->now);

        $this->manager()->clear();
        $missions = $container->get(MissionRepository::class)->findCommon();
        self::assertCount(1, $missions);
        self::assertSame(['demo:mission', $installer->findDelivered(false)?->getId()], [$missions[0]->getDeliveredAs(), $missions[0]->getTemplate()?->getId()]);
        self::assertNotSame($old, $missions[0]->getId());
        self::assertNull($this->manager()->find(Dossier::class, $former));
        // The year's new version was not installed: its former one is kept.
        self::assertFalse($result['done']);
        self::assertNotNull($installer->findYearTemplate());
    }

    public function testAFreshLibraryHasNothingToReplace(): void
    {
        $present = (int) $this->installer()->installTemplate(DeliveredTemplates::ACTOR, $this->now)?->getId();
        $rows = $this->rows();

        self::assertSame(['done' => true, 'lines' => [self::TITLE.' : à jour', self::TITLE.' : aucune ancienne version, rien à effacer']], $this->replacement()->run($this->now));
        self::assertSame([], $this->changedSince($rows));
        self::assertSame([$present => self::TITLE], $this->titles());
    }

    /** Deleted by an administrator, the former version is not brought back in a new one, and what it left waits: a company's work is not deleted before its present version is there. */
    public function testATemplateDeletedFromTheLibraryStaysDeletedAndNothingGoes(): void
    {
        $former = $this->former('mini:first');
        $this->liveOn($former);
        $this->deleteTemplate($former);
        [$rows, $files] = [$this->rows(), $this->files()];

        $result = $this->replacement()->run($this->now);

        self::assertFalse($result['done']);
        self::assertStringContainsString('rien n’est effacé', implode("\n", $result['lines']));
        $this->assertAsRead($rows, $files);
    }

    /** A key no version of this release explains is nobody's former one. */
    public function testALaterVersionIsKept(): void
    {
        $later = $this->former('mini:first:3');

        $this->replacement()->run($this->now);

        self::assertArrayHasKey($later, $this->titles());
    }

    /** The one list: the five companies shipped, all replaced by the user's decision of 2026-12-25; what it names is shipped. */
    public function testTheCompaniesReplacedAreTheFiveShipped(): void
    {
        $replaced = new DeliveredVersions()->replaced();
        self::assertSame(['demo', 'alveole', 'hautes-fourmes', 'panier-des-sucs', 'trois-rivieres'], $replaced);
        $shipped = [self::getContainer()->get(DossierSource::class)->slug(), ...new DossierCases(\dirname(__DIR__, 4).'/fixtures/cases')->slugs()];
        self::assertSame([], array_diff($replaced, $shipped));
    }

    /** The template as production has it: installed by Peyra under that key, its history silent about the version; its id. */
    private function former(?string $key): int
    {
        $id = (int) $this->installer()->installAgain(false, DeliveredTemplates::ACTOR, $this->now)->getId();
        $this->unmark($id, $key);

        return $id;
    }

    private function replacement(): TemplateReplacement
    {
        return self::getContainer()->get(TemplateReplacement::class);
    }

    private function tester(): CommandTester
    {
        $command = new ReleaseReplaceTemplatesCommand($this->replacement(), self::getContainer()->get(FormerVersionInventory::class), new MockClock($this->now), new NullLogger());
        $command->setSharedLockFactory(self::getContainer()->get(LockFactory::class));

        return new CommandTester($command);
    }
}
