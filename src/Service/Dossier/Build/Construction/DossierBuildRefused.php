<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

/**
 * A gesture on a construction refused before anything is written - a quota reached, a construction busy installing its
 * previous chunk - in French, with the seconds after which asking again makes sense (conception § 17.7.7).
 */
final class DossierBuildRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }
}
