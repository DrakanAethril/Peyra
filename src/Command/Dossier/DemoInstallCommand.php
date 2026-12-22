<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Entity\Dossier\Dossier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Source\DossierCases;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Installs the demonstration dossier, Menuiserie Vasseur SARL, as two templates of the common library
 * (plan README § 11): the first quarter of 2026, and the whole exercise 2026 before its inventory work
 * (review 3.9); in development and in production, where they are the first templates the référents
 * receive. `--case` installs another company the same way, a case of `fixtures/cases/` (step 9B.1), `all` the
 * demonstration then every case. Run again, it changes nothing: an installed template is never replaced nor
 * deleted - what a teacher did to it stays. An installation cut short leaves nothing (DemoInstaller): run it again. In
 * production the cases install themselves at the first start after their deploy (app:release:install-cases).
 */
#[AsCommand(name: 'app:demo:install', description: 'Installe le dossier de démonstration (Menuiserie Vasseur SARL), ou un cas d’entreprise, dans la bibliothèque commune')]
final class DemoInstallCommand extends Command
{
    private const string ALL = 'all';

    public function __construct(private readonly DemoInstaller $installer, private readonly ClockInterface $clock, private readonly DossierCases $cases)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('case', null, InputOption::VALUE_REQUIRED, 'Le cas à installer (un dossier de fixtures/cases/), ou « all » : la démonstration puis tous les cas');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $case = $input->getOption('case');
        $installers = null === $case || self::ALL === $case ? ['Le dossier de démonstration' => $this->installer] : [];
        foreach (self::ALL === $case ? $this->cases->slugs() : (\is_string($case) ? [$case] : []) as $slug) {
            $source = $this->cases->find($slug);
            if (null === $source) {
                $io->error(\sprintf('Aucun cas « %s ». Cas présents : %s.', $slug, implode(', ', $this->cases->slugs()) ?: 'aucun'));

                return Command::INVALID;
            }
            $installers['Le cas '.$slug] = $this->installer->from($source);
        }
        foreach ($installers as $name => $installer) {
            $this->install($installer, $name, $io);
        }

        return Command::SUCCESS;
    }

    /** The first quarter's template, then the whole exercise's (review 3.9) when the source carries one: each installed once. */
    private function install(DemoInstaller $installer, string $name, SymfonyStyle $io): void
    {
        $actor = $this->getName() ?? 'app:demo:install';
        $this->tell($installer->installTemplate($actor, $this->clock->now()), $name, $io);
        if ($installer->hasYearTemplate()) {
            $this->tell($installer->installYearTemplate($actor, $this->clock->now()), $name.', exercice 2026,', $io);
        }
    }

    private function tell(?Dossier $installed, string $name, SymfonyStyle $io): void
    {
        if (null === $installed) {
            $io->note($name.' est déjà installé : rien n’est fait.');

            return;
        }
        $io->success(\sprintf('%s (%s) installé dans la bibliothèque commune (dossier n° %d).', $installed->getName(), $installed->getLibraryTitle(), $installed->getId()));
    }
}
