<?php

declare(strict_types=1);

namespace App\Service\Dossier\Source;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The company cases the repository ships beside the demonstration (lot 9, step 9B.1): each folder of `fixtures/cases/`
 * that holds a `company.yaml` is one, named by its folder and written in the files of `fixtures/demo/`.
 */
final readonly class DossierCases
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/cases')]
        private string $directory,
    ) {
    }

    /** @return list<string> the cases there, by name */
    public function slugs(): array
    {
        $slugs = array_map(static fn (string $path): string => basename(\dirname($path)), glob($this->directory.'/*/company.yaml') ?: []);
        sort($slugs);

        return $slugs;
    }

    /** The case's files, or null when no case bears that name. */
    public function find(string $slug): ?DossierSource
    {
        return \in_array($slug, $this->slugs(), true) ? new DirectorySource($this->directory.'/'.$slug) : null;
    }
}
