<?php

declare(strict_types=1);

namespace App\Command\Dossier;

use App\Service\Dossier\Release\FormerVersionInventory;
use App\Service\Dossier\Release\FormerVersions;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Every row a release deletes with former versions, named before one goes, and every one kept for a doubt (steps 9D.P and 14.3). */
trait SaysFormerVersions
{
    /** @param bool $installs whether the command installs a present version that is missing beside a former one */
    private function say(SymfonyStyle $io, FormerVersions $versions, FormerVersionInventory $inventory, bool $installs): void
    {
        foreach ($versions->read() as $version) {
            $io->section($version->title);
            if ($version->isEmpty()) {
                $io->writeln('Aucune ancienne version : rien à effacer.');
                continue;
            }
            $io->writeln(match (true) {
                !$version->waits() => \sprintf('La version actuelle est le dossier n° %d. Ce qui part :', $version->current),
                $installs && [] !== $version->templates => 'La nouvelle version est installée d’abord, les missions communes refaites dessus. Ce qui part ensuite :',
                default => 'La version actuelle n’est pas dans la bibliothèque commune : rien n’est effacé tant qu’elle n’y est pas.',
            });
            $io->listing($inventory->lines($version));
        }
        $doubts = $versions->doubts();
        $io->section('Gardé pour un doute');
        [] === $doubts ? $io->writeln('Rien.') : $io->listing($doubts);
    }
}
