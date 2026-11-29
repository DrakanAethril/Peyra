<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\ORM\EntityManagerInterface;

/**
 * For a test about the millésimes themselves: the test database is prepared with them installed
 * (with the demonstration that reads them, tests/README.md), and this test starts without any. The
 * rows go by SQL inside the test's transaction (RegulatoryValue is append-only for the ORM); DAMA
 * brings them back at its end. No other table points at them. In a file of its own: ParaTest hands
 * out files.
 */
trait StartsWithoutRegulatoryValues
{
    private static function forgetRegulatoryValues(EntityManagerInterface $entityManager): void
    {
        $entityManager->getConnection()->executeStatement('DELETE FROM regulatory_value');
    }
}
