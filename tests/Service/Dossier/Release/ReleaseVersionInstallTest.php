<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\DossierKind;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Source\DirectorySource;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\ReleaseTasks;
use App\Tests\Support\FingerprintsRows;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The present version of a delivered template installed in a library that has a former one (step 12.4), on the trial case
 * `mini` standing for the demonstration: under its title, once; what is there keeps every row (the former version's
 * deletion is FormerVersionDeletionTest's); one that fails leaves nothing.
 */
final class ReleaseVersionInstallTest extends KernelTestCase
{
    use FingerprintsRows;

    private const string TITLE = 'Mésange, à-nouveaux 2026';

    private EntityManagerInterface $entityManager;
    private \DateTimeImmutable $now;
    private ?string $directory = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-24 10:00');
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(RegulatorySync::class)->run($this->now);
    }

    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
        parent::tearDown();
    }

    public function testThePresentVersionIsInstalledOnceAndTheFormerLeftToItsDeletion(): void
    {
        $former = $this->installedBefore();
        $before = $this->rows();

        self::assertSame(['mini:first'], $this->install()->pending());
        $said = $this->install()->run($this->now);

        self::assertStringContainsString('l’ancienne (dossier n° '.$former.') est effacée ensuite', $said[0] ?? '');
        self::assertSame([self::TITLE, self::TITLE], $this->titles());
        self::assertSame([], $this->changedSince($before), 'Rien de ce qui était là ne change.');

        // Done: a second run finds nothing, a present version deleted since is not brought back.
        self::assertSame([[], []], [$this->install()->pending(), $this->install()->run($this->now)]);
        $current = $this->installer()->findDelivered(false) ?? throw new \LogicException('Installed.');
        self::assertGreaterThan($former, $current->getId());
        self::getContainer()->get(DossierEraser::class)->deleteDossier($current);
        self::assertSame([], $this->install()->run($this->now));
        self::assertSame([self::TITLE], $this->titles());
    }

    public function testAProductionWhoseCorrectedVersionsAreThereAlreadyIsLeftAsItIs(): void
    {
        $this->installedBefore();
        $this->installer()->installAgain(false, DeliveredTemplates::ACTOR, $this->now);
        $this->entityManager->clear();
        $before = $this->rows();

        self::assertSame([self::TITLE.' : à jour'], $this->install()->run($this->now));
        self::assertSame([], $this->changedSince($before));
        self::assertCount(2, $this->titles());
    }

    public function testATemplateOfTheSameNameThatPeyraDidNotInstallCallsForNothing(): void
    {
        // Same company, same title, but its history was not opened by the installation: somebody's.
        $this->installedBefore('app:autre');
        $before = $this->rows();

        self::assertStringContainsString('aucun modèle d’origine', $this->install()->run($this->now)[0] ?? '');
        self::assertSame([self::TITLE], $this->titles());
        self::assertSame([], $this->changedSince($before));
        self::assertSame([], $this->install()->pending());
    }

    public function testADeletedOriginalBringsNothingAndAFreshLibraryIsLeftAsItIs(): void
    {
        $original = $this->installedBefore();
        self::getContainer()->get(DossierEraser::class)->deleteDossier($this->dossier($original));
        self::assertStringContainsString('rien n’est installé', $this->install()->run($this->now)[0] ?? '');
        self::assertSame([], $this->titles());

        // Installed by this version, marked: there is nothing to correct.
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM release_task WHERE name = ?', [ReleaseVersionInstall::TASK_PREFIX.'mini:first']);
        $this->installer()->installTemplate(DeliveredTemplates::ACTOR, $this->now);
        self::assertStringContainsString('à jour', $this->install()->run($this->now)[0] ?? '');
        self::assertSame([self::TITLE], $this->titles());
    }

    public function testAnInstallationThatFailsLeavesNothingAndIsTakenUpAgain(): void
    {
        $this->installedBefore();
        // Faulty at its last entry: hundreds of rows are written by then.
        $this->directory = sys_get_temp_dir().'/peyra-version-'.bin2hex(random_bytes(6));
        new Filesystem()->mirror(self::mini(), $this->directory.'/mini');
        $entries = $this->directory.'/mini/entries.yaml';
        file_put_contents($entries, str_replace("account: '701000'", "account: '709999'", (string) file_get_contents($entries)));
        $before = $this->rows();

        try {
            $this->install($this->directory.'/mini')->run($this->now);
            self::fail('La source est fautive.');
        } catch (\Throwable $error) {
            self::assertStringContainsString('FV-2026-0001', $error->getMessage());
        }
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame([self::TITLE], $this->titles());
        self::assertSame([], $this->changedSince($before));
        self::assertSame(['mini:first'], $this->install()->pending());

        self::assertStringContainsString('nouvelle version installée', $this->install()->run($this->now)[0] ?? '');
        self::assertCount(2, $this->titles());
    }

    /** The template as the release before installed it, without its mark; its id. */
    private function installedBefore(string $actor = DeliveredTemplates::ACTOR): int
    {
        $id = (int) $this->installer()->installTemplate($actor, $this->now)?->getId();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE dossier SET delivered_as = NULL WHERE id = ?', [$id]);
        $this->entityManager->clear();

        return $id;
    }

    private function installer(string $directory = ''): DemoInstaller
    {
        return self::getContainer()->get(DemoInstaller::class)->from(new DirectorySource('' === $directory ? self::mini() : $directory));
    }

    /** The task with the trial case in the demonstration's place, and no other company. */
    private function install(string $directory = ''): ReleaseVersionInstall
    {
        $container = self::getContainer();

        return new ReleaseVersionInstall(
            $this->installer($directory),
            new DirectorySource('' === $directory ? self::mini() : $directory),
            new DossierCases(\dirname(self::mini())),
            $container->get(DeliveredTemplates::class),
            $container->get(ReleaseCaseInstall::class),
            $container->get(ReleaseTasks::class),
            $container->get(EntityManagerInterface::class),
            [],
        );
    }

    private static function mini(): string
    {
        return \dirname(__DIR__, 3).'/Fixtures/Cases/mini';
    }

    private function dossier(int $id): Dossier
    {
        return $this->entityManager->find(Dossier::class, $id) ?? throw new \LogicException('Saved.');
    }

    /** @return list<string> the common library's titles of the company, oldest first */
    private function titles(): array
    {
        $this->entityManager->clear();

        return array_map(static fn (Dossier $one): string => $one->getLibraryTitle(), array_values(array_filter(
            $this->entityManager->getRepository(Dossier::class)->findBy(['kind' => DossierKind::Template, 'owner' => null], ['id' => 'ASC']),
            static fn (Dossier $one): bool => str_starts_with($one->getLibraryTitle(), 'Mésange'),
        )));
    }
}
