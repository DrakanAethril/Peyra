<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;

/**
 * A correspondence the teacher imposed for a mission (conception § 15): this code of Sage stands
 * for that code of the dossier, whatever the rule says - as long as the dossier holds it.
 */
final readonly class SageDecision
{
    public function __construct(
        public SageCodeKind $kind,
        /** The code of Sage, as SageCorrespondenceRules::key() writes it. */
        public string $code,
        /** An account's number, a third party's code, a journal's code in the dossier. */
        public string $target,
    ) {
    }
}
