<?php

declare(strict_types=1);

namespace App\Tests\Controller\EInvoicing;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ctrl K finds the electronic invoice screens by their names and a deposited invoice by its flow number or
 * its invoice number (step 6.3m), whichever side of the dossier the person may read.
 */
final class EInvoiceSearchTest extends WebTestCase
{
    use EInvoicingScenario;

    public function testTheScreensAndADepositedInvoiceAreFound(): void
    {
        [$client, $dossier] = $this->school();
        $fiche = $this->validatedInvoice($client, $dossier);
        $this->deposit($client, $fiche);
        $base = '/d/'.$dossier->getId();

        $hrefs = static fn (string $query): array => $client->request('GET', $base.'/search', ['q' => $query])
            ->filter('turbo-frame#px-cmdk-results [role="option"]')->each(static fn ($option): string => (string) $option->attr('href'));

        self::assertSame($base.'/documents/einvoices/ereporting', $hrefs('e-reporting')[0]);
        self::assertContains($base.'/documents/einvoices/issued', $hrefs('factures électroniques'));
        self::assertContains($base.'/documents/einvoices/received', $hrefs('factures électroniques'));
        self::assertContains($base.'/documents/einvoices/statuses', $hrefs('cycle de vie'));
        self::assertSame($base.'/documents/platform/issued/FV-2026-0001', $hrefs('FX-2026-000001')[0]);
        self::assertContains($base.'/documents/platform/issued/FV-2026-0001', $hrefs('fv-2026-0001'));
        self::assertSame([], array_filter($hrefs('FX-2026-000099'), static fn (string $href): bool => str_contains($href, '/platform/')));
    }
}
