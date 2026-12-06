<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\Platform;

use App\Enum\EInvoicing\LifecycleStatus as S;
use App\Service\EInvoicing\Platform\LifecycleCodes;
use App\Service\EInvoicing\Platform\LifecycleRules;
use App\Service\EInvoicing\Platform\LifecycleTable;
use App\Service\Shared\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lifecycle's sequences (step 6.3d), read from config/einvoicing/lifecycle.yaml: a status out of
 * sequence is REJ_INC, 210 and 213 end everything, 212 repeats while the sums collected per rate stay
 * within the invoice's TTC at that rate (REJ_ENCAISSEMENT).
 */
final class LifecycleRulesTest extends TestCase
{
    /** @param list<S> $posted */
    #[DataProvider('accepted')]
    public function testASequenceIsAccepted(array $posted, S $next): void
    {
        self::assertNull(LifecycleRules::refusal(self::table(), $posted, $next));
    }

    /** @return iterable<string, array{list<S>, S}> */
    public static function accepted(): iterable
    {
        $made = [S::Deposited, S::Issued, S::Received, S::MadeAvailable];
        yield 'a deposit first' => [[], S::Deposited];
        yield 'a rejection first' => [[], S::Rejected];
        yield 'the platform after the deposit' => [[S::Deposited], S::Issued];
        yield 'made available after received' => [[S::Deposited, S::Issued, S::Received], S::MadeAvailable];
        yield 'taken over' => [$made, S::TakenOver];
        yield 'approved after taken over' => [[...$made, S::TakenOver], S::Approved];
        yield 'completed after suspended' => [[...$made, S::Suspended], S::Completed];
        yield 'payment sent after approved' => [[...$made, S::Approved], S::PaymentSent];
        yield 'collected twice' => [[...$made, S::Collected], S::Collected];
        yield 'approved after a collection, read on the status before it' => [[...$made, S::TakenOver, S::Collected], S::Approved];
        yield 'refused after disputed' => [[...$made, S::Disputed], S::Refused];
    }

    /** @param list<S> $posted */
    #[DataProvider('refused')]
    public function testASequenceIsRefused(array $posted, S $next, string $says): void
    {
        $fault = LifecycleRules::refusal(self::table(), $posted, $next);

        self::assertNotNull($fault);
        self::assertSame('REJ_INC', $fault->code);
        self::assertStringContainsString($says, $fault->motive);
    }

    /** @return iterable<string, array{list<S>, S, string}> */
    public static function refused(): iterable
    {
        $made = [S::Deposited, S::Issued, S::Received, S::MadeAvailable];
        yield 'nothing before a buyer status' => [[], S::Approved, 'ne peut pas être le premier'];
        yield 'deposited twice' => [[S::Deposited], S::Deposited, 'déjà déposée'];
        yield 'received before issued' => [[S::Deposited], S::Received, 'suit « Émise par la plateforme »'];
        yield 'after a rejection' => [[S::Rejected], S::Issued, 'n’accepte plus aucun statut'];
        yield 'after a refusal' => [[...$made, S::Refused], S::Approved, 'n’accepte plus aucun statut'];
        yield 'completed without suspension' => [[...$made, S::TakenOver], S::Completed, 'ne suit pas'];
        yield 'payment sent before approval' => [$made, S::PaymentSent, 'ne suit pas'];
        yield 'approved before made available' => [[S::Deposited, S::Issued], S::Approved, 'ne suit pas'];
    }

    public function testACollectionStaysWithinTheTtcOfItsRate(): void
    {
        $totals = ['20' => Money::euros('1200.00'), '5.5' => Money::euros('105.50')];

        self::assertNull(LifecycleRules::collectionRefusal(['20' => Money::euros('600.00')], [], $totals));
        self::assertNull(LifecycleRules::collectionRefusal(['20' => Money::euros('600.00'), '5.5' => Money::euros('105.50')], ['20' => Money::euros('600.00')], $totals));

        $over = LifecycleRules::collectionRefusal(['20' => Money::euros('600.01')], ['20' => Money::euros('600.00')], $totals);
        self::assertSame('REJ_ENCAISSEMENT', $over?->code);
        self::assertStringContainsString('200,01 encaissés', $over->motive);
        self::assertSame('REJ_ENCAISSEMENT', LifecycleRules::collectionRefusal(['10' => Money::euros('1.00')], [], $totals)?->code);
        self::assertSame('REJ_ENCAISSEMENT', LifecycleRules::collectionRefusal(['20' => Money::zero()], [], $totals)?->code);
        self::assertSame('REJ_ENCAISSEMENT', LifecycleRules::collectionRefusal([], [], $totals)?->code);
    }

    public function testACollectionIsDeclaredOnlyForVatOnReceipts(): void
    {
        self::assertNull(LifecycleRules::onReceiptsRefusal(true));
        $refusal = LifecycleRules::onReceiptsRefusal(false);
        self::assertSame('REJ_RG', $refusal?->code);
        self::assertSame('La TVA de cette facture est exigible sur les débits : son encaissement ne se déclare pas.', $refusal->motive);
    }

    private static function table(): LifecycleTable
    {
        return new LifecycleCodes(__DIR__.'/../../../../config/einvoicing/lifecycle.yaml')->table();
    }
}
