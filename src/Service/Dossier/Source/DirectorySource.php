<?php

declare(strict_types=1);

namespace App\Service\Dossier\Source;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * A dossier written as a folder of YAML files, one per part (`<part>.yaml`). As a service it is the demonstration's,
 * Menuiserie Vasseur in `fixtures/demo/` - the one place the code names that folder (NoDemonstrationBranchTest); another folder
 * is read by its own instance.
 */
final readonly class DirectorySource implements DossierSource
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/demo')]
        private string $directory,
    ) {
    }

    public function part(string $name): mixed
    {
        return Yaml::parseFile($this->origin($name));
    }

    public function slug(): string
    {
        return basename($this->directory);
    }

    public function file(string $path): ?string
    {
        $bytes = @file_get_contents($this->directory.'/'.$path);

        return false === $bytes ? null : $bytes;
    }

    public function origin(string $name): string
    {
        return $this->directory.'/'.$name.'.yaml';
    }
}
