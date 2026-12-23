<?php

declare(strict_types=1);

namespace App\Service\Shared\Background;

/** Starts one of Peyra's console commands beside the request or the scheduled task that asks for it. */
interface BackgroundCommands
{
    /** @param string $command a command's name, without arguments */
    public function start(string $command): void;
}
