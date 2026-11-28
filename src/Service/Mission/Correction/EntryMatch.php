<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * An expected entry and the student's entries found for it (step 2.11a): by the pièce
 * (`piece`, every entry of that pièce - an entry split in two is one), or by the third parties and
 * the total (`third_party_amount`).
 */
final readonly class EntryMatch
{
    public const string BY_PIECE = 'piece';
    public const string BY_THIRD_PARTY_AND_AMOUNT = 'third_party_amount';

    /** @param list<int> $submitted */
    public function __construct(
        public int $entry,
        public array $submitted,
        public string $by,
    ) {
    }
}
