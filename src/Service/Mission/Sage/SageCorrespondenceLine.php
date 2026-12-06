<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;

/** A code of Sage met in the deposits of a mission: what the rule proposes, what the teacher decided. */
final readonly class SageCorrespondenceLine
{
    public function __construct(
        public SageCodeKind $kind,
        public string $code,
        public string $label,
        /** How the rule matches it (never « decided »: the rule alone, as if nothing were imposed). */
        public SageMatch $rule,
        public ?string $ruleTarget,
        /** The code of the dossier the teacher imposed, if any. */
        public ?string $decision,
        /** How many latest deposits use the code. */
        public int $deposits,
    ) {
    }
}
