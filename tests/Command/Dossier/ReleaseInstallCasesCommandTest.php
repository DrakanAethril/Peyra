<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Command\Dossier\ReleaseInstallCasesCommand;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Shared\ReleaseTask;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierRepository;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\ReleaseTasks;
use App\Tests\Support\PreparesExam;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/**
 * The release task of step 9B.P on the trial case `tests/Fixtures/Cases/mini/`: installed once, on its own; an installation
 * that fails leaves nothing and is taken up again; what production already holds - the demonstration, its copies handed
 * out, a mission, an exam, a teacher's template - keeps every row as it was.
 */
final class ReleaseInstallCasesCommandTest extends WebTestCase
{
    use PreparesExam;

    private const string TITLE = 'Mésange, à-nouveaux 2026';
    private const string TASK = ReleaseCaseInstall::TASK_PREFIX.'mini';

    /** @var list<string> */
    private array $errors = [];
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
        parent::tearDown();
    }

    public function testItInstallsEachCaseOnceAndNeverBringsBackADeletedOne(): void
    {
        self::bootKernel();
        $tester = $this->tester(self::cases());

        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('mini', $tester->getDisplay());
        self::assertSame([[], null], [$this->installed(), $this->task()], 'Essai à blanc : rien n’est écrit.');

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertCount(1, $this->installed());
        self::assertTrue($this->task()?->isDone());
        self::assertStringContainsString('Premier modèle : '.self::TITLE, (string) $this->task()->getReport());

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('rien n’est fait', $tester->getDisplay());
        self::assertCount(1, $this->installed());

        self::getContainer()->get(DossierEraser::class)->deleteDossier($this->installed()[0]);
        self::assertSame(0, $tester->execute([]));
        self::assertSame([], $this->installed(), 'Un modèle retiré de la bibliothèque depuis ne revient pas.');
    }

    public function testAnInstallationThatFailsLeavesNothingAndIsTakenUpAgain(): void
    {
        self::bootKernel();
        // What the run syncs first is not the installation's.
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-22 10:00'));
        // Faulty at its last entry: its plan, its employees, its payslips and three entries are written by then.
        $this->directory = sys_get_temp_dir().'/peyra-cases-'.bin2hex(random_bytes(6));
        new Filesystem()->mirror(self::cases().'/mini', $this->directory.'/mini');
        $entries = $this->directory.'/mini/entries.yaml';
        $right = (string) file_get_contents($entries);
        file_put_contents($entries, str_replace("account: '701000'", "account: '709999'", $right));
        $tester = $this->tester($this->directory);
        $rows = $this->rowCounts();
        $folders = $this->folders();

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('FV-2026-0001', $tester->getDisplay());
        self::assertSame(['L’installation des cas d’entreprise a échoué ; elle reste à faire.'], $this->errors);
        self::assertSame([], $this->installed());
        self::assertSame($folders, $this->folders());
        self::assertSame(['release_task' => ($rows['release_task'] ?? 0) + 1], array_diff_assoc($this->rowCounts(), $rows), 'Aucune ligne ne reste, que la tâche commencée.');
        self::assertFalse($this->task()?->isDone());

        file_put_contents($entries, $right);
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertCount(1, $this->installed());
        self::assertTrue($this->task()->isDone());
    }

    public function testATemplateAlreadyThereIsLeftAsItIs(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $at = new \DateTimeImmutable('2026-12-22 10:00');
        $container->get(RegulatorySync::class)->run($at);
        $container->get(DemoInstaller::class)->from(new DossierCases(self::cases())->find('mini') ?? throw new \LogicException('There.'))->installTemplate('test', $at);
        $id = $this->installed()[0]->getId();

        self::assertSame(0, $this->tester(self::cases())->execute([]));
        self::assertSame([$id], array_map(static fn (Dossier $template): ?int => $template->getId(), $this->installed()));
        self::assertStringContainsString('laissé tel quel', (string) $this->task()?->getReport());
    }

    public function testWhatProductionHoldsKeepsEveryRow(): void
    {
        // An exam on a teacher's template, started; the demonstration handed out to the class, a mission given on it.
        [$client, $session] = $this->prepareExam();
        [$session] = $this->startExam($client, $session, null);
        $container = $client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-22 10:00');
        $container->get(RegulatorySync::class)->run($at);
        $demo = $container->get(DemoInstaller::class);
        $demo->installTemplate('test', $at);
        $demo->installYearTemplate('test', $at);
        $quarter = $demo->findTemplate() ?? throw new \LogicException('Installed.');
        $durand = $this->account($client, 'prof.durand') ?? throw new \LogicException('Signed in.');
        $class = $entityManager->getRepository(SchoolClass::class)->findOneBy(['name' => 'BTS CG 1']) ?? throw new \LogicException('Built.');
        $distribution = $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($quarter, $class, DistributionChoices::first()), $durand, $at);
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds($distribution) as $id) {
            $container->get(DistributionRunner::class)->make($id, $at);
        }
        $mission = $container->get(MissionSheet::class)->create($quarter, 'Avril', $durand, $at);
        $container->get(MissionAssignments::class)->give($mission, $distribution, $at->modify('+7 days'), $durand, $at);
        $entityManager->clear();
        $before = $this->rowsUpTo(null);

        self::assertSame(0, $this->tester(self::cases())->execute([]));
        self::assertCount(1, $this->installed());

        self::assertSame($before, $this->rowsUpTo($before));
    }

    private static function cases(): string
    {
        return \dirname(__DIR__, 2).'/Fixtures/Cases';
    }

    /** The command on the cases of that folder: production's are those of fixtures/cases/. */
    private function tester(string $directory): CommandTester
    {
        $container = self::getContainer();
        $locks = $container->get(LockFactory::class);
        $install = new ReleaseCaseInstall(new DossierCases($directory), $container->get(DemoInstaller::class), $container->get(RegulatorySync::class), $container->get(ReleaseTasks::class), $locks, $container->get(EntityManagerInterface::class));
        $logger = new class(function (string $message): void {
            $this->errors[] = $message;
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $keep)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->keep)((string) $message);
            }
        };
        // Nothing to correct: the version tasks have their own test (ReleaseVersionInstallTest).
        $versions = $container->get(ReleaseVersionInstall::class);
        foreach ($versions->pending() as $key) {
            $tasks = $container->get(ReleaseTasks::class);
            $tasks->finish($tasks->begin(ReleaseVersionInstall::TASK_PREFIX.$key, new \DateTimeImmutable('2026-12-22')), new \DateTimeImmutable('2026-12-22'), 'à jour');
        }
        $command = new ReleaseInstallCasesCommand($install, $versions, new MockClock('2026-12-22 10:00'), $logger);
        $command->setSharedLockFactory($locks);

        return new CommandTester($command);
    }

    /** @return list<Dossier> */
    private function installed(): array
    {
        return array_values(array_filter(self::getContainer()->get(DossierRepository::class)->findCommonTemplates(), static fn (Dossier $template): bool => self::TITLE === $template->getLibraryTitle()));
    }

    private function task(): ?ReleaseTask
    {
        return self::getContainer()->get(ReleaseTasks::class)->find(self::TASK);
    }

    /** @return list<string> the tables whose rows have an id */
    private function tables(): array
    {
        $tables = [];
        foreach (self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id' ORDER BY TABLE_NAME") as $table) {
            if (\is_string($table)) {
                $tables[] = $table;
            }
        }
        self::assertContains('dossier', $tables);

        return $tables;
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        foreach ($this->tables() as $table) {
            $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `'.$table.'`');
            $counts[$table] = is_numeric($count) ? (int) $count : 0;
        }

        return $counts;
    }

    /**
     * For each table its last id and the fingerprint of its rows up to it - up to `$before`'s when given.
     *
     * @param array<string, array{int, string}>|null $before
     *
     * @return array<string, array{int, string}>
     */
    private function rowsUpTo(?array $before): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $rows = [];
        foreach ($this->tables() as $table) {
            $last = $before[$table][0] ?? null;
            if (null === $last) {
                $max = $connection->fetchOne('SELECT MAX(id) FROM `'.$table.'`');
                $last = is_numeric($max) ? (int) $max : 0;
            }
            $hash = hash_init('xxh128');
            foreach ($connection->iterateAssociative('SELECT * FROM `'.$table.'` WHERE id <= ? ORDER BY id', [$last]) as $row) {
                hash_update($hash, serialize($row));
            }
            $rows[$table] = [$last, hash_final($hash)];
        }

        return $rows;
    }

    /** @return list<string> the dossiers' folders in the test's storage */
    private function folders(): array
    {
        $token = getenv('TEST_TOKEN');

        return glob(\dirname(__DIR__, 3).'/var/test-storage'.(\is_string($token) ? $token : '').'/dossiers/*') ?: [];
    }
}
