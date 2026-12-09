<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

/**
 * A door refused what the validator accepted: a fault of Peyra, not of the document (conception § 17.5.2). The message is
 * the sentence the failed chunk keeps, in French.
 */
final class DossierBuildInstallFailed extends \RuntimeException
{
    /** @param array<array-key, string> $errors the door's own words */
    public static function door(string $what, array $errors): self
    {
        return new self(\sprintf('%s n’a pas pu être installé : %s', $what, implode(' ', $errors)));
    }
}
