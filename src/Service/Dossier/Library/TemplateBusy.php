<?php

declare(strict_types=1);

namespace App\Service\Dossier\Library;

/** A template that could not be copied because another transaction holds the tables - which one the database does not say, a template being installed most often: nothing was written. */
final class TemplateBusy extends \RuntimeException
{
    public const int RETRY_SECONDS = 120;

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('La bibliothèque est occupée, par l’installation d’un modèle le plus souvent : rien n’a été copié. Réessayez dans quelques minutes.', 0, $previous);
    }
}
