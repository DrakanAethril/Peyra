<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * `app:take-away:prepare` as a process of its own, at a low priority: an archive takes a minute or two, a class asks
 * for thirty-five, and the `worker` runs its scheduled tasks one after the other - none of them waits for an archive.
 * Its errors go to the container's log (Monolog writes them on stderr). It dies with the container; the next pass
 * starts another, which goes on where it was.
 */
final readonly class BackgroundTakeAwayLauncher implements TakeAwayLauncher
{
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function launch(): void
    {
        $log = is_writable('/proc/1/fd/2') ? '/proc/1/fd/2' : '/dev/null';
        exec(\sprintf('nice -n 10 %s -d memory_limit=256M %s app:take-away:prepare --no-interaction > /dev/null 2>> %s &', escapeshellarg(\PHP_BINARY), escapeshellarg($this->projectDir.'/bin/console'), $log));
    }
}
