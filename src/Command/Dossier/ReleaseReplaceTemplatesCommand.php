<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Command\Shared\SharedLockableTrait;
use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\TemplateReplacement;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The delivered templates of the five companies replaced by their present version, with everything made from the former one deleted
 * (step 14.3, TemplateReplacement; DeliveredVersions lists them). The production container's entrypoint runs it beside the
 * site, after `app:release:install-cases` and before `app:release:delete-former-versions`, at every start - never in
 * development, test or CI; done, it does nothing. It prints every row that goes before it writes one.
 */
#[AsCommand(name: 'app:release:replace-templates', description: 'Remplace des modèles livrés par leur nouvelle version, avec leurs missions communes, puis efface l’ancienne et ce qui en vient (une seule fois)')]
final class ReleaseReplaceTemplatesCommand extends Command
{
    use SaysFormerVersions;
    use SharedLockableTrait;

    public function __construct(
        private readonly TemplateReplacement $replacement,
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
        $task = $this->replacement->task();
        if (null !== $task && $task->isDone()) {
            $io->note(\sprintf('Modèles déjà remplacés le %s : rien n’est fait.', $task->getDoneAt()?->format('d/m/Y à H:i')));

            return Command::SUCCESS;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        if (!$dryRun && !$this->lock()) {
            $io->warning('Un autre remplacement des modèles est en cours.');

            return Command::SUCCESS;
        }

        try {
            $this->say($io, $this->replacement->versions(), $this->inventory, true);
            if ($dryRun) {
                $io->note('Essai à blanc : rien n’a été écrit.');

                return Command::SUCCESS;
            }
            $result = $this->replacement->run($this->clock->now());
        } catch (\Throwable $error) {
            $this->logger->error('Le remplacement des modèles livrés a échoué ; il reprendra au prochain passage.', ['exception' => $error]);
            $io->error('Remplacement interrompu : '.$error->getMessage());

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
}
