<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Service\Dossier\Copy\OrphanFiles;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists the files a killed copy or a deletion crossed by an upload left in the storage (OrphanFiles), and deletes nothing:
 * by hand only, never scheduled (review 15.R). `--dry-run` is accepted and changes nothing.
 */
#[AsCommand(name: 'app:storage:sweep', description: 'Liste, sans rien supprimer, les fichiers de plus de 30 jours dont le dossier n’existe pas')]
final class SweepStorageCommand extends Command
{
    public function __construct(private readonly OrphanFiles $orphans, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Le seul mode de cette commande : elle ne supprime jamais rien');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $found = $this->orphans->find($this->clock->now());
        foreach ($found as $id => $one) {
            $io->writeln(\sprintf('Dossier n° %d, absent de la base : %d fichier(s), écrits du %s au %s.', $id, $one['files'], $one['from']->format('d/m/Y'), $one['to']->format('d/m/Y')));
        }
        $io->writeln([] === $found ? 'Aucun fichier de plus de 30 jours sans dossier.' : 'Rien n’est supprimé : ces fichiers ne gênent personne.');

        return Command::SUCCESS;
    }
}
