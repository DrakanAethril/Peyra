<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\DatabaseReconnectListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The database server restarted under a worker (step 7.7): the worker's connection is dead, and the
 * first request used to answer 500. Here the connection is killed by the server itself (`KILL`
 * from a second connection, which is what a restart does to every client); the listener drops it
 * and the next query opens a fresh one. Connections of their own: the tests' shared one holds a
 * transaction.
 */
final class DatabaseReconnectListenerTest extends KernelTestCase
{
    public function testAConnectionTheServerDroppedIsReopenedBeforeTheRequestReadsTheDatabase(): void
    {
        $worker = $this->connect();
        $before = $worker->fetchOne('SELECT CONNECTION_ID()');
        self::assertIsNumeric($before);
        $this->connect()->executeStatement('KILL '.$before);

        self::assertTrue(new DatabaseReconnectListener($worker)->reviveIfDead());
        $after = $worker->fetchOne('SELECT CONNECTION_ID()');
        self::assertNotSame($before, $after);
        $worker->close();
    }

    public function testALiveConnectionIsKept(): void
    {
        $worker = $this->connect();
        $id = $worker->fetchOne('SELECT CONNECTION_ID()');

        self::assertFalse(new DatabaseReconnectListener($worker)->reviveIfDead());
        self::assertSame($id, $worker->fetchOne('SELECT CONNECTION_ID()'));
        $worker->close();
    }

    public function testAConnectionNotOpenYetIsLeftAlone(): void
    {
        $worker = $this->connect();

        self::assertFalse(new DatabaseReconnectListener($worker)->reviveIfDead());
        self::assertFalse($worker->isConnected());
    }

    private function connect(): Connection
    {
        /** @var Connection $shared */
        $shared = self::getContainer()->get('doctrine.dbal.default_connection');
        $params = $shared->getParams();
        unset($params['wrapperClass']);

        return DriverManager::getConnection($params);
    }
}
