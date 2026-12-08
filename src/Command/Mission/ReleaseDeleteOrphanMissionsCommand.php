<?php

declare(strict_types=1);

namespace App\Command\Mission;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Mission\Release\OrphanMission;
use App\Service\Mission\Release\OrphanMissionDeletion;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The release task of step 10.P: the missions whose template is gone deleted with their answer keys
 * (OrphanMissionDeletion). The production container's entrypoint runs it at its first start after the deploy,
 * after 9A.P's reset, never in development, test or CI; once done it does nothing. A failure is logged at error
 * level and leaves the task to the next start.
 */
#[AsCommand(name: 'app:release:delete-orphan-missions', description: 'Suppression des missions dont le dossier modèle n’existe plus, avec leurs corrigés (livraison de décembre 2026, une seule fois)')]
final class ReleaseDeleteOrphanMissionsCommand extends Command
{
    use SharedLockableTrait;

    public function __construct(private readonly OrphanMissionDeletion $deletion, private readonly ClockInterface $clock, private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nommer chaque mission orpheline et ce qui partirait avec elle, sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $task = $this->deletion->task();
        if (null !== $task && $task->isDone()) {
            $io->note(\sprintf('Suppression des missions orphelines déjà faite le %s : rien n’est fait.', $task->getDoneAt()?->format('d/m/Y à H:i')));

            return Command::SUCCESS;
        }
        if ((bool) $input->getOption('dry-run')) {
            $this->table($io, $this->deletion->orphans());
            $io->note('Essai à blanc : rien n’a été écrit.');

            return Command::SUCCESS;
        }
        if (!$this->lock()) {
            $io->warning('Une autre suppression des missions orphelines est en cours.');

            return Command::SUCCESS;
        }

        try {
            $found = $this->deletion->run($this->clock->now());
        } catch (\Throwable $error) {
            $this->logger->error('La suppression des missions orphelines a échoué ; elle reprendra au prochain démarrage.', ['exception' => $error]);
            $io->error('Suppression des missions orphelines interrompue : '.$error->getMessage());

            return Command::FAILURE;
        }
        if (null === $found) {
            $io->note('Suppression des missions orphelines déjà faite : rien n’est fait.');

            return Command::SUCCESS;
        }
        $this->table($io, $found);
        $deleted = \count(array_filter($found, static fn (OrphanMission $orphan): bool => null === $orphan->keptBecause));
        $io->success(\sprintf('%d %s, %d %s.', $deleted, $deleted > 1 ? 'missions orphelines supprimées avec leurs corrigés' : 'mission orpheline supprimée avec son corrigé', \count($found) - $deleted, \count($found) - $deleted > 1 ? 'gardées' : 'gardée'));

        return Command::SUCCESS;
    }

    /** @param list<OrphanMission> $orphans */
    private function table(SymfonyStyle $io, array $orphans): void
    {
        if ([] === $orphans) {
            $io->text('Aucune mission orpheline.');

            return;
        }
        $io->table(
            ['N°', 'Mission', 'Auteur', 'Modèle', 'Corrigé', 'Sort'],
            array_map(static fn (OrphanMission $orphan): array => [(string) $orphan->id, $orphan->title, $orphan->author, $orphan->template, $orphan->answerKeyLabel(), $orphan->fateLabel()], $orphans),
        );
    }
}
