<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mission;

use App\Command\Mission\PrepareMissionsCommand;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\EntryState;
use App\Enum\Mission\MissionPreparationState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\RestorePointRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Dossier\Distribution\DistributionChoices;
use App\Service\Dossier\Distribution\DistributionPlanner;
use App\Service\Dossier\Distribution\DistributionRefused;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\Mission\Preparation\MissionPreparations;
use App\Service\Shared\Background\BackgroundCommands;
use App\Tests\Support\BuildsLedger;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\RecordedCommands;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A mission that begins months after its template (step 12.4), given by prof.durand from the screen to Lucas and Manon:
 * their dossiers wait, closed, until the background command played what comes before; then each opens at the mission's
 * date, that state its new starting point. One that cannot be prepared stays as it was and is told to both sides; the
 * teacher relaunches it.
 */
final class MissionPreparationTest extends WebTestCase
{
    use BuildsLedger;
    use BuildsSchool;
    use SignsIn;

    private const string DATE = '2026-04-30';

    private KernelBrowser $client;

    /** @var array<string, int> each student's dossier */
    private array $dossiers = [];

    public function testEachDossierOpensOnceItsMonthsBeforeArePlayed(): void
    {
        $mission = $this->mission(['validate']);
        $distribution = $this->distributed();

        // Given from the screen: the teacher reads what will be done first, the command is started, nothing is played there.
        $this->submitLogin($this->client, 'prof.durand');
        $page = '/teacher/library/missions/'.$mission.'/assignments';
        $crawler = $this->client->request('GET', $page);
        self::assertStringContainsString('Cette mission commence au 30/04/2026', $crawler->filter('main')->text());
        $this->client->request('POST', $page, ['_token' => (string) $crawler->filter('main form input[name="_token"]')->last()->attr('value'), 'distribution' => (string) $distribution, 'dueOn' => new \DateTimeImmutable('+7 days')->format('Y-m-d'), 'dueTime' => '18:00']);
        self::assertResponseRedirects($page, 303, (string) $this->client->getCrawler()->filter('main')->text(''));
        self::assertSame([PrepareMissionsCommand::NAME], $this->started());
        self::assertStringContainsString('2 en préparation', $this->client->followRedirect()->filter('main')->text());
        $follow = '/teacher/missions/'.$this->assignment($mission)->getId().'/follow';
        self::assertStringContainsString('2 dossiers restent à préparer', $this->client->request('GET', $follow)->filter('main')->text());
        // A dossier nobody can open yet is not one its student has not begun.
        self::assertSelectorExists('a[href$="?state=preparing"]');
        self::assertStringContainsString('plus 2 en préparation', $this->client->getCrawler()->filter('main')->text());
        self::assertSame(['2026-03-15', 1], $this->stateOf('lucas.bernard'));

        // Meanwhile nobody opens the dossier, nothing is written in it, its date and its restore points hold.
        $this->signOut($this->client);
        $this->submitLogin($this->client, 'lucas.bernard');
        $base = '/d/'.$this->dossiers['lucas.bernard'];
        self::assertStringContainsString('En préparation', $this->client->request('GET', '/dossiers')->filter('main')->text());
        $this->client->request('GET', $base.'/company');
        self::assertResponseRedirects($base.'/preparing');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Préparation du dossier');
        self::assertStringNotContainsString('corrigé', mb_strtolower($this->client->getCrawler()->filter('main')->text()));
        $this->client->request('POST', $base.'/company');
        self::assertResponseStatusCodeSame(409);
        $this->client->request('POST', $base.'/payroll/social-portal/monthly/2026-03');
        self::assertResponseStatusCodeSame(409);
        self::assertNull(self::getContainer()->get(MissionAssignmentRepository::class)->findCurrentFor($this->dossier('lucas.bernard')), 'La mission ne règle pas encore le dossier.');
        try {
            self::getContainer()->get(Distributions::class)->moveDate($this->distribution($distribution), new \DateTimeImmutable('2026-05-01'), $this->durand(), new \DateTimeImmutable(), static fn (): bool => true);
            self::fail('La date ne se déplace pas pendant la préparation.');
        } catch (DistributionRefused $refused) {
            self::assertStringContainsString('en préparation', $refused->getMessage());
        }

        // A run stopped halfway left one « preparing » and nothing written: the next one takes it up.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        ($this->preparations($mission)[0] ?? throw new \LogicException('Asked.'))->markPreparing();
        $entityManager->flush();
        self::assertStringContainsString('2 dossier(s) traité(s) sur 2', $this->prepare());

        self::assertSame([self::DATE, 0], $this->stateOf('lucas.bernard'));
        self::assertSame([self::DATE, 0], $this->stateOf('manon.chevalier'));
        self::assertSame(1, $this->draftsOfTemplate($mission), 'Le modèle garde son brouillard.');
        $this->client->request('GET', $base.'/company');
        self::assertResponseIsSuccessful();
        self::assertSame($mission, self::getContainer()->get(MissionAssignmentRepository::class)->findCurrentFor($this->dossier('lucas.bernard'))?->getMission()->getId());
        self::assertSame([MissionPreparations::START_POINT], array_map(static fn ($point): string => $point->getName(), array_filter(self::getContainer()->get(RestorePointRepository::class)->findBy(['dossier' => $this->dossier('lucas.bernard')], ['id' => 'DESC']), static fn ($point): bool => MissionPreparations::START_POINT === $point->getName())));
        self::assertStringContainsString('0 dossier(s)', $this->prepare(), 'Rien ne se rejoue.');

        // Past the mission's date, the same mission waits for another distribution of the template.
        $later = $this->mission(['validate'], '2026-04-10');
        $this->expectRefusal('commence au 10/04/2026', $later, $distribution);
    }

    public function testADossierThatCannotBePreparedStaysAsItWasAndIsRelaunched(): void
    {
        $mission = $this->mission(['validate', ['liquidation' => ['lines' => [['account' => '999999', 'debit' => '10.00'], ['account' => '512000', 'credit' => '10.00']]]]]);
        $distribution = $this->distributed();
        $assignment = $this->give($mission, $distribution);
        $this->prepare();

        self::assertSame(['2026-03-15', 1], $this->stateOf('lucas.bernard'), 'Ni la date ni le brouillard n’ont bougé.');
        self::assertSame([MissionPreparationState::Failed, MissionPreparationState::Failed], array_map(static fn (MissionPreparation $one): MissionPreparationState => $one->getState(), $this->preparations($mission)));
        $this->submitLogin($this->client, 'lucas.bernard');
        self::assertStringContainsString('Préparation en échec', $this->client->request('GET', '/dossiers')->filter('main')->text());
        $this->client->request('GET', '/d/'.$this->dossiers['lucas.bernard'].'/company');
        self::assertResponseIsSuccessful();
        $this->signOut($this->client);

        // The teacher's alone; once what stopped it is put right, « Relancer » prepares both.
        $follow = '/teacher/missions/'.$assignment.'/follow';
        $this->submitLogin($this->client, 'prof.durand');
        $crawler = $this->client->request('GET', $follow);
        self::assertStringContainsString('En échec', $crawler->filter('main')->text());
        $token = (string) $crawler->filter('form[action="'.$follow.'/prepare"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $follow.'/prepare', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(404);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        ($entityManager->find(Mission::class, $mission) ?? throw new \LogicException('Saved.'))->startWith($this->prelude(['validate'])->toArray());
        $entityManager->flush();
        $this->client->request('POST', $follow.'/prepare', ['_token' => $token]);
        self::assertResponseRedirects($follow, 303);
        self::assertStringContainsString('2 dossier(s) traité(s) sur 2', $this->prepare());
        self::assertSame([self::DATE, 0], $this->stateOf('manon.chevalier'));
        self::assertStringNotContainsString('En échec', $this->client->request('GET', $follow)->filter('main')->text());
    }

    public function testACopyMadeAfterTheGiftIsPreparedToo(): void
    {
        $mission = $this->mission(['validate']);
        $distribution = $this->distributed(false);
        $this->give($mission, $distribution);
        self::assertSame([], $this->preparations($mission));

        $this->makeCopies($distribution);
        self::assertCount(2, $this->preparations($mission));
        $this->submitLogin($this->client, 'lucas.bernard');
        $this->client->request('GET', '/d/'.$this->dossiers['lucas.bernard'].'/company');
        self::assertResponseRedirects('/d/'.$this->dossiers['lucas.bernard'].'/preparing');
        $this->prepare();
        self::assertSame([self::DATE, 0], $this->stateOf('lucas.bernard'));
    }

    /** Review 12.R: the class's dossiers are copied by another process while the teacher gives the mission. */
    public function testADossierMadeByAnotherProcessDuringTheGiftIsPreparedToo(): void
    {
        $mission = $this->mission(['validate']);
        $distribution = $this->distributed();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $entityManager->clear();
        // What the teacher's request read before the other process ended: Manon's dossier still being copied.
        $manon = $connection->fetchAssociative('SELECT id, dossier_id FROM distribution_copy WHERE distribution_id = ? ORDER BY id DESC LIMIT 1', [$distribution]);
        \assert(\is_array($manon));
        $connection->update('distribution_copy', ['state' => 'copying', 'dossier_id' => null], ['id' => $manon['id']]);
        self::assertCount(2, self::getContainer()->get(DistributionCopyRepository::class)->findByDistribution($this->distribution($distribution)));
        $connection->update('distribution_copy', ['state' => 'ready', 'dossier_id' => $manon['dossier_id']], ['id' => $manon['id']]);

        $this->give($mission, $distribution);
        self::assertCount(2, $this->preparations($mission));
    }

    /**
     * The mission of prof.durand on a template at 15/03/2026 with one draft, its months before `$gestures`; the class,
     * Lucas and Manon, made the first time.
     *
     * @param list<mixed> $gestures
     */
    private function mission(array $gestures, string $date = self::DATE): int
    {
        if (!isset($this->client)) {
            $this->client = static::createClient();
            $this->client->disableReboot();
            $this->submitLogin($this->client, 'prof.martin');
            [, $cg1] = $this->buildYear($this->client, $this->account($this->client, 'prof.martin') ?? throw new \LogicException('Signed in.'), 2026, true);
            foreach (['lucas.bernard', 'manon.chevalier', 'prof.durand'] as $login) {
                $this->signOut($this->client);
                $this->submitLogin($this->client, $login);
            }
            $this->signOut($this->client);
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $entityManager->persist(new TeacherClass($this->durand(), $entityManager->find(SchoolClass::class, $cg1->getId()) ?? throw new \LogicException('Built.'), new \DateTimeImmutable('2026-11-28'), null));
            $template = $this->ledgerDossier();
            $this->entry($template, 'BQ', '2026-03-10', 'BQ-1', ['627000 D 12.00', '512000 C 12.00']);
            $entityManager->flush();
        }
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $template = $entityManager->getRepository(Dossier::class)->findOneBy(['kind' => 'template'], ['id' => 'DESC']) ?? throw new \LogicException('Saved.');
        $mission = self::getContainer()->get(MissionSheet::class)->create($template, 'Avril '.$date, $this->durand(), new \DateTimeImmutable());
        $mission->startWith($this->prelude($gestures, $date)->toArray());
        $entityManager->flush();

        return (int) $mission->getId();
    }

    /** @param list<mixed> $gestures */
    private function prelude(array $gestures, string $date = self::DATE): MissionPrelude
    {
        return new MissionPrelude(new \DateTimeImmutable($date), $gestures, AccountingBehaviour::LetEnter, 7);
    }

    private function distributed(bool $made = true): int
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $template = $entityManager->getRepository(Dossier::class)->findOneBy(['kind' => 'template'], ['id' => 'DESC']) ?? throw new \LogicException('Saved.');
        $class = $entityManager->getRepository(SchoolClass::class)->findOneBy(['name' => 'BTS CG 1'], ['id' => 'DESC']) ?? throw new \LogicException('Built.');
        $id = (int) $container->get(Distributions::class)->launch($container->get(DistributionPlanner::class)->plan($template, $class, DistributionChoices::first()), $this->durand(), new \DateTimeImmutable())->getId();
        if ($made) {
            $this->makeCopies($id);
        }

        return $id;
    }

    private function makeCopies(int $distribution): void
    {
        $container = self::getContainer();
        foreach ($container->get(DistributionCopyRepository::class)->findPendingIds($this->distribution($distribution)) as $id) {
            self::assertTrue($container->get(DistributionRunner::class)->make($id, new \DateTimeImmutable()));
        }
        foreach ($container->get(DistributionCopyRepository::class)->findByDistribution($this->distribution($distribution)) as $copy) {
            $this->dossiers[$copy->getStudent()?->getLogin() ?? ''] = (int) $copy->getDossier()?->getId();
        }
        self::assertSame(['lucas.bernard', 'manon.chevalier'], array_keys($this->dossiers));
    }

    private function give(int $mission, int $distribution): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return (int) self::getContainer()->get(MissionAssignments::class)->give($entityManager->find(Mission::class, $mission) ?? throw new \LogicException('Saved.'), $this->distribution($distribution), new \DateTimeImmutable('+7 days'), $this->durand(), new \DateTimeImmutable())->getId();
    }

    private function expectRefusal(string $text, int $mission, int $distribution): void
    {
        try {
            $this->give($mission, $distribution);
            self::fail('Refusée.');
        } catch (MissionRefused $refused) {
            self::assertStringContainsString($text, $refused->errors['distribution'] ?? '');
        }
    }

    private function prepare(): string
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $tester = new CommandTester(new Application($this->client->getKernel())->find(PrepareMissionsCommand::NAME));
        self::assertSame(0, $tester->execute([]));

        return $tester->getDisplay();
    }

    /** @return list<string> */
    private function started(): array
    {
        /** @var BackgroundCommands $commands the suite's own, not the one of the container PHPStan reads */
        $commands = self::getContainer()->get(BackgroundCommands::class);
        self::assertInstanceOf(RecordedCommands::class, $commands);

        return $commands->started;
    }

    /** @return array{string, int} the dossier's date and how many drafts it holds */
    private function stateOf(string $login): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $dossier = $this->dossier($login);

        return [$dossier->getDossierDate()->format('Y-m-d'), $this->drafts($dossier)];
    }

    private function draftsOfTemplate(int $mission): int
    {
        return $this->drafts(self::getContainer()->get(EntityManagerInterface::class)->find(Mission::class, $mission)?->getTemplate() ?? throw new \LogicException('Kept.'));
    }

    private function drafts(Dossier $dossier): int
    {
        $count = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM entry WHERE dossier_id = ? AND state = ?', [$dossier->getId(), EntryState::Draft->value]);

        return is_numeric($count) ? (int) $count : -1;
    }

    private function dossier(string $login): Dossier
    {
        return self::getContainer()->get(EntityManagerInterface::class)->find(Dossier::class, $this->dossiers[$login]) ?? throw new \LogicException('Copied.');
    }

    private function distribution(int $id): Distribution
    {
        return self::getContainer()->get(EntityManagerInterface::class)->find(Distribution::class, $id) ?? throw new \LogicException('Launched.');
    }

    private function assignment(int $mission): MissionAssignment
    {
        return self::getContainer()->get(MissionAssignmentRepository::class)->findOneBy(['mission' => $mission]) ?? throw new \LogicException('Given.');
    }

    /** @return list<MissionPreparation> */
    private function preparations(int $mission): array
    {
        return self::getContainer()->get(MissionPreparationRepository::class)->findByAssignment($this->assignment($mission));
    }

    private function durand(): User
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['login' => 'prof.durand']) ?? throw new \LogicException('Signed in.');
    }
}
