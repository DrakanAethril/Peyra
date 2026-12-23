<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Shared\Background\BackgroundCommands;

/** The suite starts no process: what would have been started, in order. */
final class RecordedCommands implements BackgroundCommands
{
    /** @var list<string> */
    public array $started = [];

    public function start(string $command): void
    {
        $this->started[] = $command;
    }
}
