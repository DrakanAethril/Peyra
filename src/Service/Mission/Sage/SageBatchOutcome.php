<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * What confirming a class batch did: the files deposited, the ones refused (the file's name and the
 * sentence that says why - at reading or when the deposit was planned) and the ones left without a
 * student.
 */
final readonly class SageBatchOutcome
{
    /**
     * @param list<string>                            $deposited names of the files deposited
     * @param list<array{name: string, reason: string}> $refused
     * @param list<string>                            $unassigned
     */
    public function __construct(
        public array $deposited,
        public array $refused,
        public array $unassigned,
    ) {
    }

    /** « 33 déposés · 1 refusé (…) · 1 laissé sans étudiant. » */
    public function sentence(): string
    {
        $parts = [\sprintf('%d %s', \count($this->deposited), \count($this->deposited) > 1 ? 'exports déposés' : 'export déposé')];
        if ([] !== $this->refused) {
            $parts[] = \sprintf('%d refusé%s (%s)', \count($this->refused), \count($this->refused) > 1 ? 's' : '', implode(' ; ', array_map(static fn (array $one): string => $one['name'].' : '.$one['reason'], $this->refused)));
        }
        if ([] !== $this->unassigned) {
            $parts[] = \sprintf('%d laissé%s sans étudiant (%s)', \count($this->unassigned), \count($this->unassigned) > 1 ? 's' : '', implode(', ', $this->unassigned));
        }

        return implode(' · ', $parts).'.';
    }
}
