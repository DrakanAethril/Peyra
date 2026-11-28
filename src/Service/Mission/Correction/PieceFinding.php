<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\SpotOutcome;

/**
 * One error to find on a pièce and what the student did with it (step 2.11a): `kind` is `slip` (an
 * error the teacher slipped in: its `target` and `nature`, SlippedError's), `fault` (one of the
 * generator's, `target` naming it) or `duplicate` (the pièce is a doublon's second arrival).
 */
final readonly class PieceFinding
{
    public const string SLIP = 'slip';
    public const string FAULT = 'fault';
    public const string DUPLICATE = 'duplicate';

    public function __construct(
        public int $piece,
        public string $number,
        public string $kind,
        public ?string $target,
        public ?string $nature,
        public SpotOutcome $outcome,
    ) {
    }
}
