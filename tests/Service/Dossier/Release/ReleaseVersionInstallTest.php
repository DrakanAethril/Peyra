<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Release;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DossierRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Library\TemplateCardDraft;
use App\Service\Dossier\Library\TemplateCards;
use App\Service\Dossier\Library\TemplateDuplicator;
use App\Service\Dossier\Release\DeliveredTemplates;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use App\Service\Dossier\Source\DirectorySource;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\MissionSheet;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\ReleaseTasks;
use App\Tests\Support\FingerprintsRows;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A corrected version installed beside the one production had (step 12.4), on the trial case `mini` standing for the
 * demonstration: the original's card alone is renamed, and only when it is surely the original - everything taught on it
 * keeps every row -; in doubt it is left, the new one named apart; it is done once, and one that fails leaves nothing.
 */
final class ReleaseVersionInstallTest extends KernelTestCase
{
    use FingerprintsRows;

    private const string TITLE = 'Mésange, à-nouveaux 2026';
    private const string FORMER = self::TITLE.' (ancienne version)';
    private const string CORRECTED = self::TITLE.' (version corrigée)';

    private EntityManagerInterface $entityManager;
    private User $teacher;
    private \DateTimeImmutable $now;
    private ?string $directory = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-24 10:00');
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:referent', 'referent', 'Référent', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
        self::getContainer()->get(RegulatorySync::class)->run($this->now);
    }

    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
        parent::tearDown();
    }

    public function testTheOriginalIsRenamedAndTheCorrectedVersionInstalledBesideItOnce(): void
    {
        $original = $this->installedBefore();
        $container = self::getContainer();
        $container->get(TemplateDuplicator::class)->duplicate($this->dossier($original), $this->teacher(), $this->now, 'Ma Mésange');
        $mission = $container->get(MissionSheet::class)->create($this->dossier($original), 'Ma mission', $this->teacher(), $this->now);
        $container->get(AnswerKeys::class)->play($mission, $this->teacher(), $this->now);
        $this->entityManager->flush();
        $missionId = $mission->getId();
        $before = $this->rows();

        self::assertSame(['mini:first'], $this->install()->pending());
        $said = $this->install()->run($this->now);

        self::assertSame([self::FORMER, self::TITLE], $this->titles());
        self::assertSame(self::FORMER, $this->dossier($original)->getLibraryTitle());
        self::assertStringContainsString('l’ancienne (dossier n° '.$original.') s’appelle désormais « '.self::FORMER.' »', $said[0] ?? '');
        self::assertSame(['dossier#'.$original], $this->changedSince($before), 'Rien d’autre que la carte ne change : ni la copie, ni la mission, ni son corrigé.');
        self::assertSame($original, $this->entityManager->find(Mission::class, $missionId)?->getTemplate()?->getId());

        // Done: a second run finds nothing, a corrected version deleted since is not brought back.
        self::assertSame([[], []], [$this->install()->pending(), $this->install()->run($this->now)]);
        $corrected = $this->installer()->findDelivered(false) ?? throw new \LogicException('Installed.');
        self::assertSame(self::TITLE, $corrected->getLibraryTitle());
        $container->get(DossierEraser::class)->deleteDossier($corrected);
        self::assertSame([], $this->install()->run($this->now));
        self::assertSame([self::FORMER], $this->titles());
    }

    public function testAnOriginalSomebodyChangedKeepsItsNameAndItsContent(): void
    {
        $original = $this->installedBefore();
        self::getContainer()->get(DossierDates::class)->move($this->dossier($original), new \DateTimeImmutable('2026-04-15'), $this->teacher(), $this->now);
        $this->entityManager->flush();
        $before = $this->rows();

        $said = $this->install()->run($this->now);

        self::assertStringContainsString('DOUTE', $said[0] ?? '');
        self::assertSame([self::TITLE, self::CORRECTED], $this->titles());
        self::assertSame([], $this->changedSince($before));
    }

    public function testAnOriginalAnAdministratorRenamedKeepsTheirName(): void
    {
        $original = $this->installedBefore();
        $draft = TemplateCardDraft::of($this->dossier($original));
        $draft->title = 'Mésange, pour nos classes';
        self::assertTrue(self::getContainer()->get(TemplateCards::class)->save($this->dossier($original), $draft, $this->teacher()));
        $this->entityManager->flush();
        $before = $this->rows();

        $said = $this->install()->run($this->now);

        self::assertStringContainsString('garde son nom', $said[0] ?? '');
        self::assertSame(['Mésange, pour nos classes', self::TITLE], $this->titles());
        self::assertSame([], $this->changedSince($before));
    }

    public function testATemplateOfTheSameNameThatIsNotTheOriginalIsNotRenamed(): void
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

    public function testAnInstallationThatFailsRenamesNothingAndIsTakenUpAgain(): void
    {
        $original = $this->installedBefore();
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

        self::assertStringContainsString('version corrigée installée', $this->install()->run($this->now)[0] ?? '');
        self::assertSame([self::FORMER, self::TITLE], $this->titles());
        self::assertSame(self::FORMER, $this->dossier($original)->getLibraryTitle());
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
            $container->get(DossierRepository::class),
            $container->get(DeliveredTemplates::class),
            $container->get(ReleaseCaseInstall::class),
            $container->get(ReleaseTasks::class),
            $container->get(AuditTrail::class),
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

    private function teacher(): User
    {
        return $this->entityManager->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('Saved.');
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
