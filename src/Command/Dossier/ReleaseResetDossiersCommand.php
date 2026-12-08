<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Dossier\Release\ReleaseDossierReset;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The release reset of December 2026 (step 9A.P): every dossier handed out and everything done on them
 * deleted, the demonstration's templates installed again under IDCC 3222 (ReleaseDossierReset). The
 * production container's entrypoint runs it at its first start after the deploy, never in development, test
 * or CI; once done it does nothing. A failure is logged at error level and leaves the task to the next start.
 */
#[AsCommand(name: 'app:release:reset-dossiers', description: 'Remise à zéro des dossiers distribués et réinstallation de Menuiserie Vasseur (livraison de décembre 2026, une seule fois)')]
final class ReleaseResetDossiersCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(private readonly ReleaseDossierReset $reset, private readonly ClockInterface $clock, private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dire tout ce qui serait effacé et remplacé, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $task = $this->reset->task();
        if (null !== $task && $task->isDone()) {
            $io->note(\sprintf('Remise à zéro déjà faite le %s : rien n’est fait.', $task->getDoneAt()?->format('d/m/Y à H:i')));

            return Command::SUCCESS;
        }
        if ((bool) $input->getOption('dry-run')) {
            $this->table($io, $this->reset->inventory());
            $io->note('Essai à blanc : rien n’a été écrit.');

            return Command::SUCCESS;
        }
        if (!$this->lock()) {
            $io->warning('Une autre remise à zéro est en cours.');

            return Command::SUCCESS;
        }

        try {
            $done = $this->reset->run($this->getName() ?? 'app:release:reset-dossiers', $this->clock->now());
        } catch (\Throwable $error) {
            $this->logger->error('La remise à zéro des dossiers distribués a échoué ; elle reprendra au prochain démarrage.', ['exception' => $error]);
            $io->error('Remise à zéro interrompue : '.$error->getMessage());

            return Command::FAILURE;
        }
        if (null === $done) {
            $io->note('Remise à zéro déjà faite : rien n’est fait.');

            return Command::SUCCESS;
        }
        $this->table($io, $done);
        $io->success('Dossiers distribués effacés, Menuiserie Vasseur réinstallé.');

        return Command::SUCCESS;
    }

    /** @param array<string, int> $inventory */
    private function table(SymfonyStyle $io, array $inventory): void
    {
        $io->table(['Nature', 'Nombre'], array_map(static fn (string $label, int $count): array => [$label, (string) $count], array_keys($inventory), $inventory));
    }
}
