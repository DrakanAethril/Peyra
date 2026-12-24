<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Dossier\Release\FormerVersionDeletion;
use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\FormerVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The former versions of the delivered templates deleted with what was made from them (step 9D.P, FormerVersionDeletion).
 * The production container's entrypoint runs it beside the site, after `app:release:install-cases` and before
 * `app:release:install-missions`, at every start - never in development, test or CI; done, it does nothing. It prints
 * every row that goes before it deletes one, and every one it keeps for a doubt.
 */
#[AsCommand(name: 'app:release:delete-former-versions', description: 'Efface les anciennes versions des modèles livrés, avec ce qui en vient (une seule fois)')]
final class ReleaseDeleteFormerVersionsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(
        private readonly FormerVersionDeletion $deletion,
        private readonly FormerVersions $versions,
        private readonly FormerVersionInventory $inventory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dire tout ce qui partirait et tout ce qui serait gardé pour un doute, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $task = $this->deletion->task();
        if (null !== $task && $task->isDone()) {
            $io->note(\sprintf('Anciennes versions déjà effacées le %s : rien n’est fait.', $task->getDoneAt()?->format('d/m/Y à H:i')));

            return Command::SUCCESS;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        if (!$dryRun && !$this->lock()) {
            $io->warning('Un autre effacement des anciennes versions est en cours.');

            return Command::SUCCESS;
        }

        try {
            $this->say($io);
            if ($dryRun) {
                $io->note('Essai à blanc : rien n’a été écrit.');

                return Command::SUCCESS;
            }
            $result = $this->deletion->run($this->clock->now());
        } catch (\Throwable $error) {
            $this->logger->error('L’effacement des anciennes versions a échoué ; il reprendra au prochain passage.', ['exception' => $error]);
            $io->error('Effacement interrompu : '.$error->getMessage());

            return Command::FAILURE;
        }
        $io->section('Fait');
        $io->listing($result['lines']);
        $io->writeln(\sprintf('Mémoire : %d Mo au plus.', memory_get_peak_usage(true) >> 20));
        if (!$result['done']) {
            $io->warning('Il reste à faire : la suite au prochain passage.');
        }

        return Command::SUCCESS;
    }

    private function say(SymfonyStyle $io): void
    {
        foreach ($this->versions->read() as $version) {
            $io->section($version->title);
            if ($version->isEmpty()) {
                $io->writeln('Aucune ancienne version : rien à effacer.');
                continue;
            }
            $io->writeln($version->waits() ? 'La version actuelle n’est pas dans la bibliothèque commune : rien n’est effacé tant qu’elle n’y est pas.' : \sprintf('La version actuelle est le dossier n° %d. Ce qui part :', $version->current));
            $io->listing($this->inventory->lines($version));
        }
        $doubts = $this->versions->doubts();
        $io->section('Gardé pour un doute');
        [] === $doubts ? $io->writeln('Rien.') : $io->listing($doubts);
        $typed = $this->deletion->typedValues();
        if ([] !== $typed) {
            $io->section('Valeurs réglementaires du 01/12/2026 saisies par un administrateur');
            $io->writeln('Elles restent telles quelles ; les modèles actuels ne les lisent que si elles ont été saisies avant leur installation.');
            $io->listing($typed);
        }
    }
}
