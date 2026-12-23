<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Dossier\Release\ReleaseCaseInstall;
use App\Service\Dossier\Release\ReleaseVersionInstall;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The company cases installed in the common library, once each (step 9B.P, ReleaseCaseInstall), then the corrected
 * versions of the templates it had before, beside them (step 12.4, ReleaseVersionInstall). The production
 * container's entrypoint runs it beside the site, which does not wait for it, at every start - never in development,
 * test or CI; every case done, it does nothing. A failure is logged at error level and leaves the task to be done.
 */
#[AsCommand(name: 'app:release:install-cases', description: 'Installe les cas d’entreprise livrés dans la bibliothèque commune (une seule fois chacun, sans toucher à l’existant)')]
final class ReleaseInstallCasesCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(private readonly ReleaseCaseInstall $install, private readonly ReleaseVersionInstall $versions, private readonly ClockInterface $clock, private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nommer les cas qui restent à installer, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pending = [...$this->install->pending(), ...array_map(static fn (string $key): string => 'version corrigée de '.$key, $this->versions->pending())];
        if ([] === $pending) {
            $io->note('Chaque cas d’entreprise, chaque version corrigée a déjà été installé : rien n’est fait.');

            return Command::SUCCESS;
        }
        if ((bool) $input->getOption('dry-run')) {
            $io->listing($pending);
            $io->note('Essai à blanc : rien n’a été écrit.');

            return Command::SUCCESS;
        }
        if (!$this->lock()) {
            $io->warning('Une autre installation des cas est en cours.');

            return Command::SUCCESS;
        }

        try {
            // First the cases the library lacks, then the corrected versions of those it had before (step 12.4).
            foreach ($this->install->run($this->clock->now()) as $slug => $lines) {
                $io->success(['Cas '.$slug, ...$lines]);
            }
            foreach ($this->versions->run($this->clock->now()) as $line) {
                $io->success($line);
            }
        } catch (\Throwable $error) {
            $this->logger->error('L’installation des cas d’entreprise a échoué ; elle reste à faire.', ['exception' => $error]);
            $io->error('Installation des cas interrompue : '.$error->getMessage());

            return Command::FAILURE;
        }
        $io->writeln(\sprintf('Mémoire : %d Mo au plus.', memory_get_peak_usage(true) >> 20));

        return Command::SUCCESS;
    }
}
