<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Dossier\Copy\OrphanFiles;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The files a killed copy or a deletion crossed by an upload left in the storage (OrphanFiles, step 15.2), scheduled daily:
 * it deletes no dossier, no account, no enrolment, and no file of a dossier that exists. What it says is the worker's log.
 */
#[AsCommand(name: 'app:storage:sweep', description: 'Supprime du stockage les fichiers de plus de 30 jours dont le dossier n’existe pas')]
final class SweepStorageCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(private readonly OrphanFiles $orphans, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dit ce qui partirait, sans rien supprimer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->lock()) {
            $io->note('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $dryRun = true === $input->getOption('dry-run');
        $swept = $this->orphans->sweep($this->clock->now(), $dryRun);
        foreach ($swept as $id => $one) {
            $io->writeln(\sprintf('Dossier n° %d, absent de la base : %d fichier(s) %s, écrits du %s au %s.', $id, $one['files'], $dryRun ? 'à supprimer' : 'supprimé(s)', $one['from']->format('d/m/Y'), $one['to']->format('d/m/Y')));
        }
        if ([] === $swept) {
            $io->writeln('Aucun fichier sans dossier à supprimer.');
        }

        return Command::SUCCESS;
    }
}
