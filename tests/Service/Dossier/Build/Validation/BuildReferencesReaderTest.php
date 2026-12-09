<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Validation;

use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Regulatory\RegulatoryValueRepository;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Referential\Referential;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The snapshot the validator reads, built from what Peyra has installed (step 10.3): the reference charts padded to six
 * digits, the référentiel's activities, the standard plan de paie, and the ARCEP's fiction ranges as sourced in
 * `config/build/fiction.yaml`.
 */
final class BuildReferencesReaderTest extends KernelTestCase
{
    private const string FICTION = __DIR__.'/../../../../../config/build/fiction.yaml';

    public function testItReadsWhatPeyraHasInstalled(): void
    {
        $container = self::getContainer();
        $dir = (string) $container->getParameter('kernel.project_dir');
        $reader = new BuildReferencesReader(
            $container->get(ReferenceCharts::class),
            $container->get(RegulatoryValueRepository::class),
            $container->get(CollectiveAgreementRepository::class),
            $container->get(Referential::class),
            $container->get(RegulatoryReader::class),
            $dir.'/fixtures/payroll/standard-plan.yaml',
            $dir.'/config/build/fiction.yaml',
        );

        $references = $reader->read();

        $accounts = $references->accountsFor(new \DateTimeImmutable('2026-01-01'));
        self::assertArrayHasKey('512000', $accounts);
        self::assertArrayHasKey('681120', $accounts);
        self::assertArrayNotHasKey('60', $accounts, 'a two-digit heading is not an account of the dossier');
        self::assertNotSame([], $references->accountsFor(new \DateTimeImmutable('2020-01-01')));
        self::assertContains('A1.2', $references->activities);
        self::assertContains('3000', $references->payrollItems);
        self::assertSame(['019900', '026191', '035301', '046571', '053649', '063998'], $references->phoneRoots);
        foreach (array_keys($references->agreements) as $idcc) {
            self::assertMatchesRegularExpression('/^\d{4}$/', (string) $idcc);
        }
        self::assertSame($references->millesimes, array_values(array_unique($references->millesimes)));
        $day = new \DateTimeImmutable('2026-03-14');
        self::assertSame(($references->regulatoryAt)($day), ($references->regulatoryAt)($day), 'a day is read once');
    }

    public function testTheFictionRangesAreSourced(): void
    {
        $data = Yaml::parseFile(self::FICTION);
        self::assertIsArray($data);
        $phones = $data['phones'] ?? null;
        self::assertIsArray($phones);

        self::assertSame('https://www.arcep.fr/uploads/tx_gsavis/25-2215.pdf', $phones['source']);
        self::assertTrue($phones['verified']);
        self::assertSame('2026-12-08', $phones['consulted']);
        self::assertSame(['01 99 00', '02 61 91', '03 53 01', '04 65 71', '05 36 49', '06 39 98'], $phones['roots']);
    }

    public function testARootIsSixDigits(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fiction');
        self::assertIsString($file);
        file_put_contents($file, "phones:\n  roots: ['04 65 7']\n");

        try {
            $this->expectException(\InvalidArgumentException::class);
            BuildReferencesReader::phoneRoots($file);
        } finally {
            unlink($file);
        }
    }
}
