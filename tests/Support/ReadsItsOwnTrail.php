<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Audit\AuditEvent;
use App\Enum\Audit\AuditAction;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The audit lines this test wrote, and only those: the test database starts with the trail of what it
 * was prepared with (the demonstration's thousands of entries, tests/README.md), so a test that
 * reads « every line of this action » reads from where the trail stood when it began. In a file of
 * its own: ParaTest hands out files.
 */
trait ReadsItsOwnTrail
{
    private int $trailStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $start = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM audit_event');
        $this->trailStart = is_numeric($start) ? (int) $start : 0;
    }

    /** @return list<AuditEvent> the lines of that action written since the test began, oldest first */
    private function audit(AuditAction $action): array
    {
        /* @var list<AuditEvent> */
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEvent::class)->createQueryBuilder('e')
            ->andWhere('e.action = :action')
            ->andWhere('e.id > :start')
            ->setParameter('action', $action)
            ->setParameter('start', $this->trailStart)
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
