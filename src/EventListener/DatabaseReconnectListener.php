<?php

declare(strict_types=1);

namespace App\EventListener;

use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A worker keeps its database connection from one request to the next (FrankenPHP worker mode):
 * after the database server restarted, the first request of each worker used to answer 500
 * (« MySQL server has gone away »), the connection kept being a dead one (step 7.7). Before anything
 * reads the database, a connection already open is asked `SELECT 1`; a dead one is closed, and
 * DBAL opens a fresh one at the next query. Nothing is done when the connection is not open yet
 * (a fresh worker, or one Doctrine's idle listener just closed) or inside a transaction (the tests'
 * own, which a reconnection would silently end).
 */
final readonly class DatabaseReconnectListener
{
    public function __construct(private Connection $connection)
    {
    }

    /** After Doctrine's idle-connection listener (192), before the firewall and the session read the database. */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 191)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->reviveIfDead();
        }
    }

    /** Whether the connection had to be dropped. */
    public function reviveIfDead(): bool
    {
        if (!$this->connection->isConnected() || $this->connection->isTransactionActive()) {
            return false;
        }
        try {
            $this->connection->executeQuery('SELECT 1');

            return false;
        } catch (\Throwable) {
            // A dead connection says so as a DBAL exception, or first as a PHP warning made an
            // exception in debug mode (« Error while sending QUERY packet »): either way, it is dropped.
            $this->connection->close();

            return true;
        }
    }
}
