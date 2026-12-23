<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Service\Shared\Background\BackgroundCommands;

/** `app:take-away:prepare` as a process of its own: an archive takes a minute or two, a class asks for thirty-five. */
final readonly class BackgroundTakeAwayLauncher implements TakeAwayLauncher
{
    public function __construct(private BackgroundCommands $commands)
    {
    }

    public function launch(): void
    {
        $this->commands->start('app:take-away:prepare');
    }
}
