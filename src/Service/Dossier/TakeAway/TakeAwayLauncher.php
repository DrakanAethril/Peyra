<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

/** Starts the work that prepares the archives beside the scheduled tasks, without waiting for it (step 6.4a). */
interface TakeAwayLauncher
{
    public function launch(): void;
}
