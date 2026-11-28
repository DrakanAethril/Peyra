<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\PieceGapType;

/** What became of one pièce of the student, against the answer key (step 2.11a). */
final readonly class PieceGap
{
    public function __construct(
        public int $piece,
        public string $number,
        public PieceGapType $type,
    ) {
    }

    /** What makes two students' gaps the same (the view by error): the pièce's number and the type. */
    public function signature(): string
    {
        return $this->type->value.'|'.EntryComparator::piece($this->number);
    }
}
