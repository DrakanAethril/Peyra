<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * A part of a form drawn as one table: its columns and its lines. `net`: the balance sheet's assets,
 * whose third column (net) the form prints without a case - the first column less the second.
 */
final readonly class LiasseSection
{
    /**
     * @param list<string>     $columns
     * @param list<LiasseLine> $lines
     */
    public function __construct(
        public ?string $title,
        public array $columns,
        public bool $net,
        public array $lines,
    ) {
    }
}
