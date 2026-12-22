<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Play;

use App\Service\Mission\Play\EInvoicingTaskRules;
use PHPUnit\Framework\TestCase;

/** What ticks the e-invoicing tasks of a mission (step 6.3j1): « fait », every thing that awaited the gesture, and one at least. */
final class EInvoicingTaskRulesTest extends TestCase
{
    public function testEveryInvoiceInTheScopeIsDeposited(): void
    {
        $invoice = static fn (array $over): array => $over + ['date' => '2026-03-10', 'individual' => false, 'country' => 'FR', 'deposited' => true];
        self::assertTrue(EInvoicingTaskRules::deposited([$invoice([])], '2026-03-01'));
        self::assertFalse(EInvoicingTaskRules::deposited([$invoice([]), $invoice(['deposited' => false])], '2026-03-01'));
        self::assertFalse(EInvoicingTaskRules::deposited([], '2026-03-01'), 'Nothing deposited ticks nothing.');
        self::assertFalse(EInvoicingTaskRules::deposited([$invoice([])], null), 'An unknown issuing date ticks nothing.');
        // Outside the platform's scope: before the issuing, to an individual, to a customer abroad - left undeposited.
        self::assertTrue(EInvoicingTaskRules::deposited([$invoice([]), $invoice(['date' => '2026-02-28', 'deposited' => false]), $invoice(['individual' => true, 'deposited' => false]), $invoice(['country' => 'BE', 'deposited' => false])], '2026-03-01'));
        self::assertTrue(EInvoicingTaskRules::deposited([$invoice(['country' => ''])], '2026-03-01'), 'A customer with no country is in France.');
        self::assertFalse(EInvoicingTaskRules::deposited([$invoice(['individual' => true])], '2026-03-01'));
    }

    public function testEveryRefusedInvoiceIsCancelled(): void
    {
        self::assertTrue(EInvoicingTaskRules::cancelled([['closed' => true, 'cancelled' => true], ['closed' => false, 'cancelled' => false]]));
        self::assertFalse(EInvoicingTaskRules::cancelled([['closed' => true, 'cancelled' => true], ['closed' => true, 'cancelled' => false]]));
        self::assertFalse(EInvoicingTaskRules::cancelled([['closed' => false, 'cancelled' => false]]), 'Nothing refused ticks nothing.');
    }

    public function testACollectionIsDeclaredAndNothingIsLeftOver(): void
    {
        $invoice = static fn (array $over): array => $over + ['closed' => false, 'onReceipts' => true, 'allocated' => 120000, 'declared' => 120000];
        self::assertTrue(EInvoicingTaskRules::collected([$invoice([])]));
        self::assertFalse(EInvoicingTaskRules::collected([$invoice([]), $invoice(['declared' => 0])]), 'A payment left undeclared.');
        self::assertFalse(EInvoicingTaskRules::collected([$invoice(['allocated' => 0, 'declared' => 0])]), 'Nothing declared ticks nothing.');
        self::assertTrue(EInvoicingTaskRules::collected([$invoice([]), $invoice(['declared' => 0, 'onReceipts' => false]), $invoice(['declared' => 0, 'closed' => true])]), 'VAT on debits, a refused invoice: nothing to declare.');
        self::assertFalse(EInvoicingTaskRules::collected([$invoice(['allocated' => 150000])]), 'A second payment after the first 212.');
    }

    public function testEveryReceivedInvoiceIsAnswered(): void
    {
        self::assertTrue(EInvoicingTaskRules::answered([[202, 204, 205], [202, 210], [202, 206], [202, 207]]));
        self::assertFalse(EInvoicingTaskRules::answered([[202, 205], [202, 204]]), 'Taken over is not an answer.');
        self::assertFalse(EInvoicingTaskRules::answered([[202, 208]]), 'Suspended is not an answer.');
        self::assertFalse(EInvoicingTaskRules::answered([]));
    }

    public function testEveryPeriodIsFiledAndAccepted(): void
    {
        self::assertTrue(EInvoicingTaskRules::filed([['period' => 'transactions|2026-03-01', 'accepted' => true]], false));
        self::assertTrue(EInvoicingTaskRules::filed([['period' => 'transactions|2026-03-01', 'accepted' => false], ['period' => 'transactions|2026-03-01', 'accepted' => true]], false), 'Filed again after a rejection.');
        self::assertFalse(EInvoicingTaskRules::filed([['period' => 'transactions|2026-03-01', 'accepted' => true], ['period' => 'payments|2026-03-01', 'accepted' => false]], false));
        self::assertFalse(EInvoicingTaskRules::filed([['period' => 'transactions|2026-03-01', 'accepted' => false]], false));
        self::assertFalse(EInvoicingTaskRules::filed([], false));
        self::assertFalse(EInvoicingTaskRules::filed([['period' => 'transactions|2026-11-01', 'accepted' => true]], true), 'What the template filed is not the mission\'s work: December waits.');
    }
}
