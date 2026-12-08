<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Dossier\BuildRefusalCode;

/**
 * A chunk refused at its shape (family « Forme », conception § 17.4.2): the first fault, where it is in the document
 * (`operations[17].lines[1].rate`, indices from zero), its stable code, what is wrong with the values in cause, and what
 * to do. Nothing has been read further.
 */
final class BuildShapeError extends \RuntimeException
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
