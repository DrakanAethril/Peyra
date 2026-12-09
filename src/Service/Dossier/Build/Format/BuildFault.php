<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Dossier\BuildRefusalCode;

/**
 * The first fault of a chunk (conception § 17.4.2-17.4.3), whatever its family: where it is in the document
 * (`operations[17].lines[1].rate`, indices from zero), its stable code, what is wrong with the values in cause, and what
 * to do. The chunk is refused whole and nothing is read further; BuildValidator turns it into a BuildRefusal.
 */
class BuildFault extends \RuntimeException
{
    public function __construct(
        public readonly BuildRefusalCode $refusal,
        public readonly string $path,
        string $message,
        public readonly string $fix,
    ) {
        parent::__construct($message);
    }
}
