<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Release;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionRepository;
use App\Repository\Regulatory\RegulatoryValueRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\AnswerKey\DeliveredMissions;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\ReleaseTasks;
use App\Tests\Support\FingerprintsRows;
use App\Tests\Support\RegulatoryFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The delivered missions put in the common library (step 12.4), on two of the demonstration's first template: « Avril,
 * de la pièce à l’écriture » and its Sage twin. Each has its answer key recorded and no author, nothing is given to
 * anybody; a second run adds nothing, one deleted since is not brought back, one that fails leaves nothing and is taken
 * up again, one whose template was changed waits.
 */
final class ReleaseMissionInstallTest extends KernelTestCase
{
    use FingerprintsRows;

    private const string TITLE = 'Avril, de la pièce à l’écriture';
    private const string KEY = 'demo:mission';
    private const string REPORTED = 'demo:payroll:fixed-term-end';

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-24 10:00');
        $container = self::getContainer();
        $container->get(RegulatorySync::class)->run($this->now);
        $installer = $container->get(DemoInstaller::class);
        if (null === $installer->findDelivered(false)) {
            $installer->installTemplate('test', $this->now);
        }
        // The two missions of the test alone: the others' tasks are done.
        $tasks = $container->get(ReleaseTasks::class);
        foreach (array_keys($this->keys()) as $key) {
            if (!\in_array($key, [self::KEY, 'demo:sage'], true)) {
                $tasks->finish($tasks->begin(ReleaseMissionInstall::TASK_PREFIX.$key, $this->now), $this->now, 'essai');
            }
        }
        $container->get(EntityManagerInterface::class)->clear();
    }

    public function testEachIsInstalledOnceWithItsAnswerKeyAndGivenToNobody(): void
    {
        $before = $this->rows();
        self::assertSame([self::TITLE.' (Menuiserie Vasseur)', 'Avril sur Sage (Menuiserie Vasseur)'], $this->install()->pending());

        $said = $this->install()->run($this->now);

        self::assertSame([2, [], []], [\count($said['installed']), $said['waiting'], $said['failed']]);
        self::assertSame([], $this->changedSince($before), 'Rien de ce qui était là ne change, le modèle compris.');
        $container = self::getContainer();
        $missions = $container->get(MissionRepository::class)->findCommon();
        self::assertEqualsCanonicalizing([self::TITLE, 'Avril sur Sage'], array_map(static fn (Mission $one): string => $one->getTitle(), $missions));
        foreach ($missions as $mission) {
            self::assertNull($mission->getAuthor());
            self::assertTrue($container->get(AnswerKeyStatus::class)->isRecorded($mission));
            $copy = $container->get(MissionAnswerKeyRepository::class)->findOneByMission($mission)?->getDossier();
            self::assertSame([DossierKind::AnswerKey, null], [$copy?->getKind(), $copy?->getOwner()]);
            self::assertSame(0, $container->get(EntityManagerInterface::class)->getRepository(MissionAssignment::class)->count(['mission' => $mission]));
        }

        self::assertSame([], $this->install()->pending());
        $rows = $this->rows();
        self::assertSame(['installed' => [], 'waiting' => [], 'failed' => []], $this->install()->run($this->now));
        self::assertSame($rows, $this->rows());

        // An administrator took one away: it does not come back.
        $container->get(MissionEraser::class)->delete($container->get(MissionRepository::class)->findOneBy(['deliveredAs' => self::KEY]) ?? throw new \LogicException('Installed.'));
        $this->install()->run($this->now);
        self::assertCount(1, $container->get(MissionRepository::class)->findCommon());
    }

    public function testOneInstalledByARunKilledBeforeItSaidSoIsNotMadeTwice(): void
    {
        $this->install()->run($this->now);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE release_task SET done_at = NULL, report = NULL WHERE name = ?', [ReleaseMissionInstall::TASK_PREFIX.self::KEY]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertStringContainsString('déjà dans la bibliothèque', $this->install()->run($this->now)['installed'][0] ?? '');
        self::assertCount(2, self::getContainer()->get(MissionRepository::class)->findCommon());
    }

    public function testATemplateSomebodyChangedHoldsItsMissionsBack(): void
    {
        $template = self::getContainer()->get(DemoInstaller::class)->findDelivered(false) ?? throw new \LogicException('Installed.');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE dossier SET kind = ? WHERE id = ?', [DossierKind::Snapshot->value, $template->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $said = $this->install()->run($this->now);

        self::assertSame([[], 2, []], [$said['installed'], \count($said['waiting']), $said['failed']]);
        self::assertStringContainsString('Vasseur, à-nouveaux 2026', $said['waiting'][0] ?? '');
        self::assertCount(2, $this->install()->pending(), 'Cherchées de nouveau au prochain démarrage.');

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE dossier SET kind = ? WHERE id = ?', [DossierKind::Template->value, $template->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertCount(2, $this->install()->run($this->now)['installed']);
    }

    public function testOneThatFailsLeavesNothingHoldsNoOtherBackAndIsTakenUpAgain(): void
    {
        // The last pièce of April proposes nothing to post: its mission, its copy and the pièces before are written by then.
        $connection = self::getContainer()->get(Connection::class);
        $template = self::getContainer()->get(DemoInstaller::class)->findDelivered(false) ?? throw new \LogicException('Installed.');
        $where = 'dossier_id = '.$template->getId()." AND number = 'DEL-2026-0016'";
        $proposal = $connection->fetchOne('SELECT proposal FROM document WHERE '.$where);
        self::assertIsString($proposal);
        $connection->executeStatement('UPDATE document SET proposal = ? WHERE '.$where, ['[]']);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $before = $this->rows();

        $said = $this->install()->run($this->now);

        self::assertCount(1, $said['failed']);
        self::assertStringContainsString(self::TITLE, $said['failed'][0]);
        self::assertSame(['Avril sur Sage'], array_map(static fn (Mission $one): string => $one->getTitle(), self::getContainer()->get(MissionRepository::class)->findCommon()));
        self::assertSame([], $this->changedSince($before));
        self::assertSame(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Dossier::class)->count(['kind' => DossierKind::AnswerKey, 'owner' => null]));

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE document SET proposal = ? WHERE '.$where, [$proposal]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertStringContainsString(self::TITLE, $this->install()->run($this->now)['installed'][0] ?? '');
        self::assertSame([], $this->install()->pending());
    }

    /**
     * Lot 13, step 13.6: a mission that reads a value this version brings, in a base the deployment script has not
     * synchronised yet (it does so after the start): the installation installs the regulatory files first - and an
     * administrator's value stays in force, whatever the file says.
     */
    public function testItInstallsTheRegulatoryValueAMissionNeedsAndLeavesAnAdministrators(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        self::assertGreaterThan(0, $connection->executeStatement('DELETE FROM regulatory_value WHERE value_key = ?', ['social.dsn.event_due_days']));
        $connection->executeStatement('DELETE FROM release_task WHERE name = ?', [ReleaseMissionInstall::TASK_PREFIX.self::REPORTED]);
        $tasks = $container->get(ReleaseTasks::class);
        foreach ([self::KEY, 'demo:sage'] as $key) {
            $tasks->finish($tasks->begin(ReleaseMissionInstall::TASK_PREFIX.$key, $this->now), $this->now, 'essai');
        }
        $container->get(EntityManagerInterface::class)->clear();

        $said = $this->install()->run($this->now);

        self::assertSame([1, [], []], [\count($said['installed']), $said['waiting'], $said['failed']]);
        self::assertSame('2026-10-07', $this->dueOnOf(self::REPORTED), 'Cinq jours ouvrés après le 30/09.');

        // A référent gave the delay another value; the mission, made again, follows it and the value stays.
        $manager = $container->get(EntityManagerInterface::class);
        $file = array_find($container->get(RegulatoryValueRepository::class)->findEffectiveOn(new \DateTimeImmutable('2026-10-02')), static fn (RegulatoryValue $value): bool => 'social.dsn.event_due_days' === $value->getKey()) ?? throw new \LogicException('Installed.');
        $teacher = new User('uidNumber:900', 'prof.essai', 'Prof Essai', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], $this->now);
        $manager->persist($teacher);
        $manager->persist(RegulatoryFixtures::byAdministrator($file, $file->getEffectiveFrom()->format('Y-m-d'), '4', $teacher));
        $manager->flush();
        $container->get(MissionEraser::class)->delete($container->get(MissionRepository::class)->findOneBy(['deliveredAs' => self::REPORTED]) ?? throw new \LogicException('Installed.'));
        $connection->executeStatement('DELETE FROM release_task WHERE name = ?', [ReleaseMissionInstall::TASK_PREFIX.self::REPORTED]);
        $manager->clear();
        self::assertCount(1, $this->install()->run($this->now)['installed']);
        self::assertSame(4, $container->get(RegulatoryReader::class)->at(new \DateTimeImmutable('2026-10-02'))->integer('social.dsn.event_due_days'));
        self::assertSame('2026-10-06', $this->dueOnOf(self::REPORTED));
    }

    private function dueOnOf(string $key): ?string
    {
        $container = self::getContainer();
        $mission = $container->get(MissionRepository::class)->findOneBy(['deliveredAs' => $key]) ?? throw new \LogicException('Installed.');

        return $container->get(MissionAnswerKeyRepository::class)->findOneByMission($mission)?->getSocialFilings()[0]['dueOn'] ?? null;
    }

    private function install(): ReleaseMissionInstall
    {
        return self::getContainer()->get(ReleaseMissionInstall::class);
    }

    /** @return array<string, string> every delivered mission's key, of the delivered companies */
    private function keys(): array
    {
        $container = self::getContainer();
        $keys = [];
        $cases = $container->get(DossierCases::class);
        foreach ([$container->get(DossierSource::class), ...array_map(static fn (string $slug): ?DossierSource => $cases->find($slug), $cases->slugs())] as $source) {
            self::assertNotNull($source);
            foreach ($container->get(DeliveredMissions::class)->of($source) as $one) {
                $keys[$one['key']] = $one['title'];
            }
        }

        return $keys;
    }
}
