<?php

declare(strict_types=1);

namespace App\Command\Mission;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Mission\SageDepositRepository;
use App\Service\Mission\Sage\SageDepositRunner;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetterInterface;

/**
 * Makes the Sage deposits still waiting - those a request could not make after its answer (a
 * worker restarted) -, the oldest first. Scheduled every minute (App\Scheduler\PeyraSchedule);
 * usually it finds nothing. Each deposit takes its own lock and its copy's, so a request making it
 * at the same moment is never doubled. It deletes nothing but the dossier a deposit replaces.
 */
#[AsCommand(name: 'app:sage-deposits:advance', description: 'Fabrique les dépôts Sage restés en attente')]
final class AdvanceSageDepositsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(
        private readonly SageDepositRepository $deposits,
        private readonly SageDepositRunner $runner,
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
        $ids = $this->deposits->findPendingIds();
        foreach ($ids as $id) {
            $this->runner->make($id, $this->clock->now());
            $this->resetter->reset();
        }
        $io->writeln(\sprintf('%d dépôt(s) Sage traité(s).', \count($ids)));

        return Command::SUCCESS;
    }
}
