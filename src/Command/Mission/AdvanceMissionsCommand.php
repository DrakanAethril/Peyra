<?php

declare(strict_types=1);

namespace App\Command\Mission;

use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Shared\Background\BackgroundCommands;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Starts `app:mission:prepare` beside the scheduled tasks when a dossier waits for its mission and nothing prepares one
 * (step 12.4): a dossier copied after the gift, or a preparation a stopped container left. Scheduled every minute.
 */
#[AsCommand(name: 'app:mission:advance', description: 'Lance la préparation des dossiers qui attendent leur mission')]
final class AdvanceMissionsCommand extends Command
{
    public function __construct(private readonly MissionPreparationRepository $pending, private readonly LockFactory $locks, private readonly BackgroundCommands $commands)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ([] === $this->pending->findPendingIds()) {
            $output->writeln('Aucun dossier n’attend sa mission.');

            return Command::SUCCESS;
        }
        $lock = $this->locks->createLock(PrepareMissionsCommand::LOCK);
        if (!$lock->acquire()) {
            $output->writeln('Une préparation est déjà en cours.');

            return Command::SUCCESS;
        }
        $lock->release();
        $this->commands->start(PrepareMissionsCommand::NAME);
        $output->writeln('Préparation lancée.');

        return Command::SUCCESS;
    }
}
