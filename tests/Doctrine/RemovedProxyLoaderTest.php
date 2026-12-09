<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Entity\Audit\AuditEvent;
use App\Enum\Audit\AuditAction;
use App\Service\Audit\AuditTrail;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A proxy removed before it was ever loaded leaves no « partially loaded » mark behind it in Doctrine
 * (ORM 3.8): the next object given its id would be read as that proxy and updated whole.
 */
final class RemovedProxyLoaderTest extends KernelTestCase
{
    public function testARemovedProxyIsLoadedFirstAndLeavesNoMark(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $event = self::getContainer()->get(AuditTrail::class)->record(AuditAction::RegulatoryValueAdded, 'test', 'regulatory_key', 'social.smic_hourly', 'SMIC');
        $manager->flush();
        $id = $event->getId();
        $manager->clear();

        $proxy = $manager->getReference(AuditEvent::class, $id);
        $unitOfWork = $manager->getUnitOfWork();
        self::assertTrue($unitOfWork->isUninitializedObject($proxy));
        self::assertArrayHasKey(spl_object_id($proxy), self::marks($unitOfWork), 'Doctrine marks a proxy as partially loaded.');

        $manager->remove($proxy);

        self::assertFalse($unitOfWork->isUninitializedObject($proxy));
        self::assertSame('SMIC', $proxy->getSummary());
        self::assertArrayNotHasKey(spl_object_id($proxy), self::marks($unitOfWork));
    }

    /** @return array<int, list<string>> */
    private static function marks(UnitOfWork $unitOfWork): array
    {
        /* @var array<int, list<string>> */
        return new \ReflectionProperty(UnitOfWork::class, 'partialObjectLoadedFields')->getValue($unitOfWork);
    }
}
