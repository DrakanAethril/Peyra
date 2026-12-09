<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Dossier\DossierBuildRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Mission\AnswerKey\BuiltMissions;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetterInterface;

/**
 * Installs the chunks of the constructions « Avec Claude » still waiting - those a request could not finish after its
 * answer (a worker restarted, a container stopped) -, the oldest construction first. Scheduled every minute
 * (App\Scheduler\PeyraSchedule); usually it finds nothing. Each pass takes the construction's lock, so a request running
 * it at the same moment is never doubled. Then it plays the answer keys of the missions `mission_create` and
 * `mission_update` wrote and a request left waiting (BuiltMissions, step 10.16b), and runs the automatic checks their
 * authors asked for (DossierBuildChecking): nothing else runs them. One construction or mission that throws is logged and
 * left for the next minute; the others are still served (step 10.R1).
 */
#[AsCommand(name: 'app:dossier-build:advance', description: 'Poursuit l’installation des morceaux des constructions « Avec Claude »')]
final class AdvanceDossierBuildsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(
        private readonly DossierBuildRepository $builds,
        private readonly DossierBuildRunner $runner,
        private readonly DossierBuildChecking $checking,
        private readonly MissionRepository $missions,
        private readonly BuiltMissions $builtMissions,
        private readonly ClockInterface $clock,
        private readonly ManagerRegistry $registry,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'services_resetter')]
        private readonly ServicesResetterInterface $resetter,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->lock()) {
            $io->note('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $ids = $this->builds->findInstallingIds();
        foreach ($ids as $id) {
            $this->isolated('construction', $id, function () use ($id): bool {
                while ($this->runner->pass($id, $this->clock->now())) {
                    $this->resetter->reset();
                }

                return true;
            });
        }
        $played = 0;
        foreach ($this->missions->findWaitingPlayIds() as $id) {
            $played += $this->isolated('mission', $id, fn (): bool => $this->builtMissions->play($id, $this->clock->now())) ? 1 : 0;
        }
        // The automatic checks asked (step 10.10), here only: a rehearsed closing does not fit in a request's end.
        $checked = 0;
        foreach ($this->builds->findCheckingIds() as $id) {
            $checked += $this->isolated('check', $id, fn (): bool => $this->checking->run($id, $this->clock->now())) ? 1 : 0;
        }
        $io->writeln(\sprintf('%d construction(s) traitée(s), %d corrigé(s) de mission joué(s), %d contrôle(s) fait(s).', \count($ids), $played, $checked));

        return Command::SUCCESS;
    }

    /**
     * One item's work, whatever it throws: logged at error level and left for the next minute, a transaction it left
     * open rolled back and the services reset, so the next item starts on a fresh manager.
     *
     * @param \Closure(): bool $work
     */
    private function isolated(string $kind, int $id, \Closure $work): bool
    {
        $connection = $this->manager()->getConnection();
        $level = $connection->getTransactionNestingLevel();
        try {
            return $work();
        } catch (\Throwable $exception) {
            $this->logger->error('app:dossier-build:advance, {kind} {id}: {message}', ['kind' => $kind, 'id' => $id, 'message' => $exception->getMessage(), 'exception' => $exception]);
            while ($connection->getTransactionNestingLevel() > $level) {
                $connection->rollBack();
            }
            if (!$this->manager()->isOpen()) {
                $this->registry->resetManager();
            }

            return false;
        } finally {
            $this->resetter->reset();
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
