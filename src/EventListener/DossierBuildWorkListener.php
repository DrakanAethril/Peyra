<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Dossier\Build\Construction\DossierBuildQueue;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Shared\Background\WorkBudget;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs passes of the constructions a request gave a chunk to, or looked at, once its answer has left
 * (kernel.terminate), for twelve seconds at most (WorkBudget), like the FEC imports (conception § 17.5.2):
 * app:dossier-build:advance, every minute, takes up what is left - and alone takes back a chunk whose pass died.
 */
final readonly class DossierBuildWorkListener
{
    public function __construct(
        private DossierBuildQueue $queue,
        private DossierBuildRunner $runner,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $budget = WorkBudget::startingNow($this->clock);
        foreach ($this->queue->take() as $id) {
            while ($budget->allowsMore() && $this->runner->pass($id, $this->clock->now(), afterAnswer: true)) {
            }
        }
    }
}
