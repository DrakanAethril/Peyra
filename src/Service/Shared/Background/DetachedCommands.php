<?php

declare(strict_types=1);

namespace App\Service\Shared\Background;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A command as a process of its own, at a low priority and with its own memory: what takes a minute or two (an archive,
 * a class's dossiers) holds neither one of the few web workers nor the `worker`, which runs its scheduled tasks one
 * after the other. Its errors go to the container's log (Monolog writes them on stderr). It dies with the container; the
 * next pass of the scheduled task starts another, which goes on where it was.
 */
final readonly class DetachedCommands implements BackgroundCommands
{
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        private string $php = \PHP_BINARY,
    ) {
    }

    public function start(string $command): void
    {
        // The shell asks whether the container's log can be written: PHP's is_writable() reads the pipe behind
        // /proc/1/fd/2 as a missing file and says no, production's errors were lost. FrankenPHP hides its own (it holds
        // capabilities): a web request's child then keeps the stderr it inherits, which is that log.
        exec(\sprintf(
            '(if [ -w /proc/1/fd/2 ]; then exec 2>> /proc/1/fd/2; fi; exec nice -n 10 %s -d memory_limit=256M %s %s --no-interaction) > /dev/null < /dev/null &',
            // A web request served by FrankenPHP has no PHP_BINARY: it is empty there.
            escapeshellarg('' === $this->php ? \PHP_BINDIR.'/php' : $this->php), escapeshellarg($this->projectDir.'/bin/console'), escapeshellarg($command),
        ));
    }
}
