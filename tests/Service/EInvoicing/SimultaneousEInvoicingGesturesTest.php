<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Two tabs at once on the simulated platform (review 6.3l): the second kernel is the other request, with its own
 * entity manager on the same connection. The request that comes second decides on what the first one wrote, never
 * on what it had loaded before - one deposit of an invoice, one terminal answer, one transmission of a period. On
 * the year template, whose December is left to the missions: FV-2026-0181 not deposited yet, the 1st decade of
 * December (FV-2026-0174, a private customer) not transmitted.
 */
final class SimultaneousEInvoicingGesturesTest extends KernelTestCase
{
    private Dossier $dossier;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installYearTemplate('test', new \DateTimeImmutable('2026-11-29 08:00'));
        $this->dossier = $installer->findYearTemplate() ?? throw new \LogicException('The year template is installed.');
    }

    public function testTheSecondTabDecidesOnWhatTheFirstWrote(): void
    {
        $other = new \App\Kernel('test', false);
        $other->boot();
        // The test container exists in the test environment only; PHPStan reads the dev one.
        $container = $other->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound
        \assert($container instanceof ContainerInterface);
        $theirs = $container->get(EntityManagerInterface::class);
        $theirDossier = $theirs->find(Dossier::class, $this->dossier->getId()) ?? throw new \LogicException('Installed.');
        $now = new \DateTimeImmutable('2026-12-06 10:00');

        self::getContainer()->get(DossierContext::class)->within($this->dossier, function () use ($container, $theirs, $theirDossier, $now): void {
            $container->get(DossierContext::class)->within($theirDossier, function () use ($container, $theirs, $theirDossier, $now): void {
                $mine = self::getContainer()->get(EntityManagerInterface::class);
                $invoice = $mine->getRepository(SalesDocument::class)->findOneBy(['dossier' => $this->dossier, 'number' => 'FV-2026-0181']) ?? throw new \LogicException('FV-2026-0181.');
                $platform = self::getContainer()->get(EInvoicePlatform::class);
                // This tab has read the invoice: not on the platform yet.
                self::assertNull($platform->ofSalesDocument($invoice));

                // Double deposit: the other tab deposits; this one is told the invoice is there already.
                $theirInvoice = $theirs->find(SalesDocument::class, $invoice->getId()) ?? throw new \LogicException('Same row.');
                self::assertTrue($container->get(EInvoicePlatform::class)->deposit($theirInvoice, 'Plateforme agréée', $now)->isDeposited());
                $second = $platform->deposit($invoice, 'Plateforme agréée', $now->modify('+1 second'));
                self::assertFalse($second->isDeposited());
                self::assertStringContainsString('ne se dépose qu’une fois', (string) $second->refusal);
                self::assertCount(1, $mine->getRepository(EInvoice::class)->findBy(['salesDocument' => $invoice]));

                // Two answers at the same instant: the other refuses it (210, terminal); this one's approval is refused.
                $einvoice = $mine->getRepository(EInvoice::class)->findOneBy(['salesDocument' => $invoice]) ?? throw new \LogicException('Deposited.');
                $theirEInvoice = $theirs->find(EInvoice::class, $einvoice->getId()) ?? throw new \LogicException('Same row.');
                self::assertNull($container->get(EInvoicePlatform::class)->recordCustomerAnswer($theirEInvoice, LifecycleStatus::Refused, 'TX_TVA_ERR', null));
                self::assertNotNull($platform->recordCustomerAnswer($einvoice, LifecycleStatus::Approved, null, null));
                $codes = array_map(static fn (EInvoiceStatus $status): int => $status->getCode()->value, $platform->statusesOf($einvoice));
                self::assertContains(210, $codes);
                self::assertNotContains(205, $codes);

                // Two transmissions of one period: the other files the 1st decade of December; this one keeps no second 300.
                $filings = self::getContainer()->get(EReportingFilings::class);
                $period = $filings->period($this->dossier, '2026-12-01') ?? throw new \LogicException('The 1st decade of December.');
                $theirPeriod = $container->get(EReportingFilings::class)->period($theirDossier, '2026-12-01') ?? throw new \LogicException('The same period.');
                self::assertNotNull($container->get(EReportingFilings::class)->file($theirDossier, $theirPeriod, 'Plateforme agréée')->filing);
                $filings->file($this->dossier, $period, 'Plateforme agréée');
                $accepted = array_filter(
                    $mine->getRepository(EReportingFiling::class)->findBy(['dossier' => $this->dossier, 'periodStart' => new \DateTimeImmutable('2026-12-01')]),
                    static fn (EReportingFiling $filing): bool => 300 === $filing->getStatus()->value,
                );
                self::assertCount(1, $accepted);
            });
        });
        $other->shutdown();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($this->dossier);
    }
}
