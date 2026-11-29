<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Development only: every answer says how many SQL queries it ran and how long they took
 * (`X-Peyra-Queries: 42; 18.3 ms`), which is what `bin/load` reads to find the screens whose count
 * grows with the data (an N+1). Reads what Doctrine's debug middleware already collects in debug
 * mode; production has neither the middleware nor this listener.
 */
#[When(env: 'dev')]
final readonly class QueryCountHeaderListener
{
    public function __construct(
        #[Autowire(service: 'doctrine.debug_data_holder')]
        private DebugDataHolder $holder,
    ) {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1000)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $count = 0;
        $milliseconds = 0.0;
        foreach ($this->holder->getData() as $queries) {
            foreach ($queries as $query) {
                ++$count;
                $milliseconds += $query['executionMS'] * 1000;
            }
        }
        $event->getResponse()->headers->set('X-Peyra-Queries', \sprintf('%d; %.1f ms', $count, $milliseconds));
    }
}
