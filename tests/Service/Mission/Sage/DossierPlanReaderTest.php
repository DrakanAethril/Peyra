<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Sage\DossierPlanAccount;
use App\Service\Mission\Sage\DossierPlanReader;
use App\Service\Mission\Sage\DossierPlanThirdParty;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsLedger;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A copy read as a Sage deposit needs it (lot 8, step 8.3): its plan as primitives and its
 * validated entries - a draft is not part of the dossier of departure -, in a fixed number of
 * queries whether the dossier holds two entries or the demonstration's whole first quarter.
 */
final class DossierPlanReaderTest extends KernelTestCase
{
    use BuildsLedger;

    public function testTheCopyIsReadAsPrimitivesInAFixedNumberOfQueries(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $small = $this->ledgerDossier();
        $this->entry($small, 'AN', '2026-01-01', 'AN-2026', ['512000 D 5000', '101300 C 5000'], true);
        $this->entry($small, 'ACH', '2026-03-12', 'FA-1', ['601000 D 100', '401000/F0001 C 100']);
        $container->get(DossierContext::class)->reset();

        $reader = $container->get(DossierPlanReader::class);
        /** @var DebugDataHolder $queries */
        $queries = $container->get('doctrine.debug_data_holder');
        $queries->reset();
        [$plan, $entries] = $reader->read($small);
        $smallCount = \count($queries->getData()['default'] ?? []);

        self::assertEquals(new DossierPlanAccount('401000', 'Fournisseurs', true, true), $plan->account('401000'));
        self::assertEquals(new DossierPlanThirdParty('F0001', '401SCIE', 'Scierie du Haut-Forez', ThirdPartyKind::Supplier, '401000'), $plan->thirdParty('F0001'));
        self::assertSame(JournalType::Bank, $plan->journal('BQ')?->type);
        self::assertSame('512000', $plan->journal('BQ')->counterpart);
        self::assertSame(['2026'], array_map(static fn ($exercise): string => $exercise->code, $plan->exercises));
        self::assertCount(12, $plan->exercises[0]->periods);
        self::assertFalse($plan->exercises[0]->closed);
        // The draft of March is not part of the departure.
        self::assertSame([[
            'journal' => 'AN',
            'date' => '2026-01-01',
            'document' => 'AN-2026',
            'lines' => [['account' => '512000', 'thirdParty' => null, 'debit' => 500_000, 'credit' => 0], ['account' => '101300', 'thirdParty' => null, 'debit' => 0, 'credit' => 500_000]],
        ]], array_values($entries));

        $container->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-12-01 09:00'));
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', new \DateTimeImmutable('2026-12-01 09:00'));
        $demo = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $queries->reset();
        [$demoPlan, $demoEntries] = $reader->read($demo);

        self::assertGreaterThan(100, \count($demoEntries));
        self::assertGreaterThan(50, \count($demoPlan->thirdParties));
        self::assertCount($smallCount, $queries->getData()['default'] ?? [], 'as many queries for the demonstration as for two entries');
    }
}
