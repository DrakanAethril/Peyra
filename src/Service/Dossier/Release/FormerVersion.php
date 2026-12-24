<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

/**
 * The former version of one delivered template and everything made from it, by number, as FormerVersions found them
 * (step 9D.P): what goes with it. Nothing here is a guess - what cannot be traced is a doubt, said apart and kept.
 */
final readonly class FormerVersion
{
    /**
     * @param string    $key           the delivery key (« demo:first »)
     * @param string    $title         the title the template bears in the library
     * @param int|null  $current       the present version, null when the library does not have it: nothing is then deleted
     * @param list<int> $templates     the former versions themselves, in the common library
     * @param list<int> $duplicates    the teachers' templates copied from them, and the copies of those
     * @param list<int> $distributions the distributions of all these templates
     * @param list<int> $handedOut     the dossiers these distributions made
     * @param list<int> $others        the dossiers made from them that neither a distribution nor a mission names: a working copy after an exam
     * @param list<int> $missions      the missions played on all these templates
     */
    public function __construct(
        public string $key,
        public string $title,
        public ?int $current,
        public array $templates,
        public array $duplicates,
        public array $distributions,
        public array $handedOut,
        public array $others,
        public array $missions,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === [...$this->templates, ...$this->duplicates, ...$this->distributions, ...$this->others, ...$this->missions];
    }

    /** Something is there to delete and the present version is not: a company always keeps a template. */
    public function waits(): bool
    {
        return null === $this->current && !$this->isEmpty();
    }
}
