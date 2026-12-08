<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

/**
 * A chunk refused at its shape (family « Forme », conception § 17.4.2): the document reader's fault, before any of the
 * validator's families is played.
 */
final class BuildShapeError extends BuildFault
{
}
