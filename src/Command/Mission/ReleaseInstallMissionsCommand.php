<?php

declare(strict_types=1);

namespace App\Command\Mission;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Mission\Release\ReleaseMissionInstall;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The missions of the shipped companies installed in the common library, once each (step 12.4, ReleaseMissionInstall).
 * The production container's entrypoint runs it beside the site after `app:release:install-cases`, at every start - never in
 * development, test or CI; every mission done, it does nothing. A failure leaves that mission to be done, and is said.
 */
#[AsCommand(name: 'app:release:install-missions', description: 'Installe les missions livrées dans la bibliothèque commune, avec leurs corrigés (une seule fois chacune, sans les donner à une classe)')]
final class ReleaseInstallMissionsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(private readonly ReleaseMissionInstall $install, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nommer les missions qui restent à installer, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pending = $this->install->pending();
        if ([] === $pending) {
            $io->note('Chaque mission livrée a déjà été installée : rien n’est fait.');

            return Command::SUCCESS;
        }
        if ((bool) $input->getOption('dry-run')) {
            $io->listing($pending);
            $io->note('Essai à blanc : rien n’a été écrit.');

            return Command::SUCCESS;
        }
        if (!$this->lock()) {
            $io->warning('Une autre installation des missions est en cours.');

            return Command::SUCCESS;
        }

        $said = $this->install->run($this->clock->now());
        if ([] !== $said['installed']) {
            $io->success([\sprintf('%d %s', \count($said['installed']), \count($said['installed']) > 1 ? 'missions installées' : 'mission installée'), ...$said['installed']]);
        }
        if ([] !== $said['waiting']) {
            $io->note(['En attente de leur modèle', ...$said['waiting']]);
        }
        $io->writeln(\sprintf('Mémoire : %d Mo au plus.', memory_get_peak_usage(true) >> 20));
        if ([] !== $said['failed']) {
            $io->error(['Missions non installées, elles restent à faire', ...$said['failed']]);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
