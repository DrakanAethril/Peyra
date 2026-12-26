<?php

declare(strict_types=1);

namespace App\Service\Dossier\Library;

/** A template that could not be copied because the base holds the library for another one's installation: nothing was written. */
final class TemplateBusy extends \RuntimeException
{
    public const int RETRY_SECONDS = 120;

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Un autre modèle est en cours d’installation dans la bibliothèque : rien n’a été copié. Réessayez dans quelques minutes.', 0, $previous);
    }
}
