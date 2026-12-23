<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Entity\Dossier\TakeAway;
use App\Repository\Dossier\TakeAwayRepository;
use App\Service\Dossier\TakeAway\TakeAwayPreparation;
use App\Service\Dossier\TakeAway\TakeAwayWorkshop;
use App\Service\Shared\Background\WorkBudget;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetterInterface;

/**
 * Prepares the archives « Emporter le dossier » waiting, the oldest asking first, one at a time (lot 6, step 6.4a).
 * Started beside the scheduled tasks by `app:take-away:advance`, or by hand (in development, where no worker runs).
 * It stops taking new ones after `--seconds`: a fresh process, on the code of the day, takes the rest within the minute.
 */
#[AsCommand(name: self::NAME, description: 'Prépare les archives « Emporter le dossier » demandées')]
final class PrepareTakeAwaysCommand extends Command
{
    use SharedLockableTrait;

    public const string NAME = 'app:take-away:prepare';

    /** The lock the trait takes, for whoever asks whether a preparation runs. */
    public const string LOCK = 'command:'.self::NAME;

    public function __construct(
        private readonly TakeAwayRepository $takeAways,
        private readonly TakeAwayPreparation $preparation,
        private readonly TakeAwayWorkshop $workshop,
        private readonly ClockInterface $clock,
        private readonly ManagerRegistry $registry,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'services_resetter')]
        private readonly ServicesResetterInterface $resetter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'Durée au-delà de laquelle aucune autre archive n’est commencée', '1200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock()) {
            $output->writeln('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $seconds = $input->getOption('seconds');
        $budget = WorkBudget::startingNow($this->clock, is_numeric($seconds) ? (int) $seconds : 0);
        $this->workshop->sweep(array_map(static fn (TakeAway $takeAway): string => $takeAway->getToken(), $this->takeAways->findBy(['id' => $this->takeAways->findPendingIds()])));
        $seen = [];
        $made = 0;
        do {
            $id = array_values(array_diff($this->takeAways->findPendingIds(), $seen))[0] ?? null;
            if (null === $id) {
                break;
            }
            $seen[] = $id;
            try {
                $made += $this->preparation->serve($id, $this->clock->now(...)) ? 1 : 0;
            } catch (\Throwable $error) {
                $this->logger->error('app:take-away:prepare, {id}: {message}', ['id' => $id, 'message' => $error->getMessage(), 'exception' => $error]);
                $this->registry->resetManager();
            }
            $this->resetter->reset();
        } while ($budget->allowsMore());
        $output->writeln(\sprintf('%d archive(s) préparée(s) sur %d demande(s), %d Mo de mémoire au plus.', $made, \count($seen), intdiv(memory_get_peak_usage(true), 1024 * 1024)));

        return Command::SUCCESS;
    }
}
