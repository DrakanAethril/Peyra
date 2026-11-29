<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Service\Dossier\Demo\DemoInstaller;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Installs the demonstration dossier, Menuiserie Vasseur SARL, as two templates of the common library
 * (plan README § 11): the first quarter of 2026, and the whole exercise 2026 before its inventory work
 * (review 3.9); in development and in production, where they are the first templates the référents
 * receive. Run again, it changes nothing: an installed template is never replaced nor
 * deleted - what a teacher did to it stays.
 */
#[AsCommand(name: 'app:demo:install', description: 'Installe le dossier de démonstration (Menuiserie Vasseur SARL) dans la bibliothèque commune')]
final class DemoInstallCommand extends Command
{
    public function __construct(private readonly DemoInstaller $installer, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $actor = $this->getName() ?? 'app:demo:install';
        // The first quarter's template, then the whole exercise's (review 3.9): each installed once.
        foreach ([[$this->installer->installTemplate(...), 'Le dossier de démonstration'], [$this->installer->installYearTemplate(...), 'Le dossier de démonstration de l’exercice 2026']] as [$install, $name]) {
            $dossier = $install($actor, $this->clock->now());
            if (null === $dossier) {
                $io->note($name.' est déjà installé : rien n’est fait.');
                continue;
            }
            $io->success(\sprintf('%s (%s) installé dans la bibliothèque commune (dossier n° %d).', $dossier->getName(), $dossier->getLibraryTitle(), $dossier->getId()));
        }

        return Command::SUCCESS;
    }
}
