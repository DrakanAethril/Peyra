<?php

declare(strict_types=1);

namespace App\Command\Mission;

use App\Command\Shared\SharedLockableTrait;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Mission\Preparation\MissionPreparations;
use App\Service\Shared\Background\TransactionRetry;
use App\Service\Shared\Background\WorkBudget;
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
 * Brings the dossiers of the missions given to where they begin, one at a time, the oldest asking first (step 12.4).
 * Started as a process of its own by the gift, and by `app:mission:advance` for what a stopped container left. The
 * services and the entity manager are emptied between two dossiers: a class weighs what one dossier weighs. After
 * `--seconds` it takes no other: a fresh process does the rest within the minute.
 */
#[AsCommand(name: self::NAME, description: 'Prépare les dossiers des missions données (date et mois préalables)')]
final class PrepareMissionsCommand extends Command
{
    use SharedLockableTrait;

    public const string NAME = 'app:mission:prepare';

    /** The lock the trait takes, for whoever asks whether a preparation runs. */
    public const string LOCK = 'command:'.self::NAME;

    public function __construct(
        private readonly MissionPreparationRepository $pending,
        private readonly MissionPreparations $preparations,
        private readonly TransactionRetry $retry,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'services_resetter')]
        private readonly ServicesResetterInterface $resetter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'Durée au-delà de laquelle aucun autre dossier n’est commencé', '1200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock()) {
            $output->writeln('Une autre exécution est en cours.');

            return Command::SUCCESS;
        }
        $seconds = $input->getOption('seconds');
        $budget = WorkBudget::startingNow($this->clock, is_numeric($seconds) ? (int) $seconds : 0);
        $seen = [];
        $made = 0;
        do {
            // Asked again at each pass: a mission given meanwhile is taken too.
            $id = array_values(array_diff($this->pending->findPendingIds(), $seen))[0] ?? null;
            if (null === $id) {
                break;
            }
            $seen[] = $id;
            try {
                $made += $this->preparations->prepare($id, $this->clock->now()) ? 1 : 0;
            } catch (\Throwable $error) {
                $this->logger->error('{command}, {id}: {message}', ['command' => self::NAME, 'id' => $id, 'message' => $error->getMessage(), 'exception' => $error]);
                $this->retry->recover();
            }
            $this->resetter->reset();
        } while ($budget->allowsMore());
        $output->writeln(\sprintf('%d dossier(s) traité(s) sur %d, %d Mo de mémoire au plus.', $made, \count($seen), intdiv(memory_get_peak_usage(true), 1024 * 1024)));

        return Command::SUCCESS;
    }
}
