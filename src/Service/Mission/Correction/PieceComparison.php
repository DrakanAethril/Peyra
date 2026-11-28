<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/** What PieceComparator found: the errors to find and what became of them, the pièces' gaps. */
final readonly class PieceComparison
{
    /**
     * @param list<PieceFinding> $findings
     * @param list<PieceGap>     $gaps
     */
    public function __construct(
        public array $findings,
        public array $gaps,
    ) {
    }

    /** The errors there were to find (« Erreurs repérées : 2 sur 3 »: the 3). */
    public function toFind(): int
    {
        return \count($this->findings);
    }

    public function spotted(): int
    {
        return \count(array_filter($this->findings, static fn (PieceFinding $finding): bool => $finding->outcome->isSpotted()));
    }
}
