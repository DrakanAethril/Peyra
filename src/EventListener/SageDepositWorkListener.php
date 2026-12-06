<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Mission\Sage\SageDepositQueue;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Shared\Background\WorkBudget;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes the Sage deposits a request received or sent back, once its answer has left
 * (kernel.terminate), for twelve seconds at most (WorkBudget), like the FEC imports
 * (FecImportWorkListener): app:sage-deposits:advance, every minute, takes up what is left.
 */
final readonly class SageDepositWorkListener
{
    public function __construct(
        private SageDepositQueue $queue,
        private SageDepositRunner $runner,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $budget = WorkBudget::startingNow($this->clock);
        foreach ($this->queue->take() as $id) {
            if (!$budget->allowsMore()) {
                return;
            }
            $this->runner->make($id, $this->clock->now());
        }
    }
}
