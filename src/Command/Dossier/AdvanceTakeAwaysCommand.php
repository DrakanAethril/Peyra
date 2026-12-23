<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Dossier\TakeAway\TakeAwayLauncher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Starts `app:take-away:prepare` beside the scheduled tasks when an archive is waiting and nothing prepares one (lot
 * 6, step 6.4a). Scheduled every minute; it never prepares anything itself, so it holds the worker for an instant only.
 */
#[AsCommand(name: 'app:take-away:advance', description: 'Lance la préparation des archives « Emporter le dossier » demandées')]
final class AdvanceTakeAwaysCommand extends Command
{
    public function __construct(private readonly TakeAwayRepository $takeAways, private readonly LockFactory $locks, private readonly TakeAwayLauncher $launcher)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->takeAways->hasPending()) {
            $output->writeln('Aucune archive demandée.');

            return Command::SUCCESS;
        }
        $lock = $this->locks->createLock(PrepareTakeAwaysCommand::LOCK);
        if (!$lock->acquire()) {
            $output->writeln('Une préparation est déjà en cours.');

            return Command::SUCCESS;
        }
        $lock->release();
        $this->launcher->launch();
        $output->writeln('Préparation lancée.');

        return Command::SUCCESS;
    }
}
