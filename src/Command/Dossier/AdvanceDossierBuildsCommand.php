<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Dossier\DossierBuildRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Mission\AnswerKey\BuiltMissions;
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
 * authors asked for (DossierBuildChecking): nothing else runs them.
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
            while ($this->runner->pass($id, $this->clock->now())) {
                $this->resetter->reset();
            }
            $this->resetter->reset();
        }
        $played = 0;
        foreach ($this->missions->findWaitingPlayIds() as $id) {
            $played += $this->builtMissions->play($id, $this->clock->now()) ? 1 : 0;
            $this->resetter->reset();
        }
        // The automatic checks asked (step 10.10), here only: a rehearsed closing does not fit in a request's end.
        $checked = 0;
        foreach ($this->builds->findCheckingIds() as $id) {
            $checked += $this->checking->run($id, $this->clock->now()) ? 1 : 0;
            $this->resetter->reset();
        }
        $io->writeln(\sprintf('%d construction(s) traitée(s), %d corrigé(s) de mission joué(s), %d contrôle(s) fait(s).', \count($ids), $played, $checked));

        return Command::SUCCESS;
    }
}
