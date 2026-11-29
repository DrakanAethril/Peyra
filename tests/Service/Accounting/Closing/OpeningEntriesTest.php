<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Closing;

use App\Service\Accounting\Closing\ClosingLine;
use App\Service\Accounting\Closing\OpeningEntries;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The à-nouveaux of a small exercise worked out by hand (step 3.8): the closing balance sheet becomes the
 * opening one, open items carried one by one, the result on 120 or 129, the entry balanced.
 */
final class OpeningEntriesTest extends TestCase
{
    private const array LETTRABLE = ['401000', '411000'];

    public function testTheOpeningBalanceIsTheClosingOne(): void
    {
        $lines = [
            // The opening of 2026.
            self::line('512000', 3_000_000, 0, 'AN-2026'),
            self::line('101300', 0, 3_000_000, 'AN-2026'),
            // A sale paid: lettered A, settled.
            self::line('411000', 120_000, 0, 'FA01', 'C0001', 'A', '2026-02-15'),
            self::line('706000', 0, 100_000, 'FA01'),
            self::line('445710', 0, 20_000, 'FA01'),
            self::line('512000', 120_000, 0, 'RG01'),
            self::line('411000', 0, 120_000, 'RG01', 'C0001', 'A'),
            // A sale due next year: carried with its due date.
            self::line('411000', 240_000, 0, 'FA02', 'C0002', null, '2027-01-31'),
            self::line('706000', 0, 200_000, 'FA02'),
            self::line('445710', 0, 40_000, 'FA02'),
            // A purchase not paid.
            self::line('607000', 50_000, 0, 'F0001'),
            self::line('445660', 10_000, 0, 'F0001'),
            self::line('401000', 0, 60_000, 'F0001', 'F0001'),
            // A purchase paid in part: a partial letter, both lines carried.
            self::line('606000', 100_000, 0, 'F0002'),
            self::line('401000', 0, 100_000, 'F0002', 'F0002', 'b'),
            self::line('401000', 40_000, 0, 'VIR-F0002', 'F0002', 'b'),
            self::line('512000', 0, 40_000, 'VIR-F0002'),
            // An amount waiting for its account.
            self::line('471000', 5_000, 0, 'ATT1'),
            self::line('512000', 0, 5_000, 'ATT1'),
        ];

        $opening = OpeningEntries::compute($lines, '2026', 'Solde au 31/12/2026');

        // 706 3 000,00 less 607 500,00 and 606 1 000,00: a profit of 1 500,00.
        self::assertSame(150_000, $opening->result->cents);
        self::assertSame([
            ['101300', '', 'Solde au 31/12/2026', 0, 3_000_000, null],
            ['401000', 'F0001', 'F0001 · Libellé F0001', 0, 60_000, null],
            ['401000', 'F0002', 'F0002 · Libellé F0002', 0, 100_000, null],
            ['401000', 'F0002', 'VIR-F0002 · Libellé VIR-F0002', 40_000, 0, null],
            ['411000', 'C0002', 'FA02 · Libellé FA02', 240_000, 0, '2027-01-31'],
            ['445660', '', 'Solde au 31/12/2026', 10_000, 0, null],
            ['445710', '', 'Solde au 31/12/2026', 0, 60_000, null],
            ['471000', '', 'Solde au 31/12/2026', 5_000, 0, null],
            // 30 000,00 + 1 200,00 - 400,00 - 50,00
            ['512000', '', 'Solde au 31/12/2026', 3_075_000, 0, null],
            ['120000', '', 'Résultat de l’exercice 2026', 0, 150_000, null],
        ], array_map(self::row(...), $opening->lines));
        // 33 700,00 on each side.
        self::assertSame(3_370_000, $opening->debit()->cents);
        self::assertSame(3_370_000, $opening->credit()->cents);
        self::assertTrue($opening->isBalanced());
        self::assertTrue($opening->leftOut->isZero());

        // Account by account, the opening balance sheet is the closing one.
        $closing = [];
        foreach ($lines as $line) {
            if ($line->classDigit() <= 5) {
                $closing[$line->account] = ($closing[$line->account] ?? 0) + $line->balance()->cents;
            }
        }
        $carried = [];
        foreach ($opening->lines as $line) {
            if ('120000' !== $line->account) {
                $carried[$line->account] = ($carried[$line->account] ?? 0) + $line->debit->cents - $line->credit->cents;
            }
        }
        $closing = array_filter($closing);
        ksort($closing);
        ksort($carried);
        self::assertSame($closing, $carried);
    }

    /**
     * Review 3.9: 2027 is open before 2026 closes. F0001's December invoice (1 200,00) is lettered A with
     * its payment of January 2027, and F0002's (500,00) lettered b in part with a January instalment;
     * F0003's December invoice is lettered C with its December payment. The two open items are carried
     * with their letter, so that their group stays whole in 2027; the settled one is carried by nobody.
     */
    public function testAGroupSharedWithTheNextExerciseKeepsItsLetter(): void
    {
        $opening = OpeningEntries::compute([
            self::line('607000', 170_000, 0, 'FF12'),
            self::line('401000', 0, 120_000, 'FF12', 'F0001', 'A'),
            self::line('401000', 0, 50_000, 'FF13', 'F0002', 'b'),
            self::line('606000', 30_000, 0, 'FF14'),
            self::line('401000', 0, 30_000, 'FF14', 'F0003', 'C'),
            self::line('401000', 30_000, 0, 'RG14', 'F0003', 'C'),
            self::line('512000', 0, 30_000, 'RG14'),
        ], '2026', 'Solde au 31/12/2026', ['401000|F0001|A', '401000|F0002|B']);

        self::assertSame([
            ['401000', 'F0001', 'FF12 · Libellé FF12', 0, 120_000, null],
            ['401000', 'F0002', 'FF13 · Libellé FF13', 0, 50_000, null],
            ['512000', '', 'Solde au 31/12/2026', 0, 30_000, null],
            ['129000', '', 'Résultat de l’exercice 2026', 200_000, 0, null],
        ], array_map(self::row(...), $opening->lines));
        self::assertSame([0 => 'A', 1 => 'b'], $opening->letters);
        self::assertTrue($opening->isBalanced());
    }

    public function testALossGoesTo129(): void
    {
        $opening = OpeningEntries::compute([
            self::line('607000', 80_000, 0, 'F1'),
            self::line('512000', 0, 80_000, 'F1'),
        ], '2026', 'Solde au 31/12/2026');

        self::assertSame(-80_000, $opening->result->cents);
        self::assertSame([
            ['512000', '', 'Solde au 31/12/2026', 0, 80_000, null],
            ['129000', '', 'Résultat de l’exercice 2026', 80_000, 0, null],
        ], array_map(self::row(...), $opening->lines));
        self::assertTrue($opening->isBalanced());
    }

    public function testClassesEightAndNineAreLeftOutAndUnbalanceTheEntry(): void
    {
        $opening = OpeningEntries::compute([
            self::line('801000', 10_000, 0, 'E1'),
            self::line('512000', 0, 10_000, 'E1'),
        ], '2026', 'Solde au 31/12/2026');

        self::assertSame(10_000, $opening->leftOut->cents);
        self::assertFalse($opening->isBalanced());
    }

    public function testANothingExerciseCarriesNothing(): void
    {
        $opening = OpeningEntries::compute([], '2026', 'Solde au 31/12/2026');

        self::assertSame([], $opening->lines);
        self::assertTrue($opening->result->isZero());
        self::assertTrue($opening->isBalanced());
    }

    private static function line(string $account, int $debit, int $credit, string $document, string $thirdParty = '', ?string $letter = null, ?string $due = null): ClosingLine
    {
        return new ClosingLine($account, \in_array($account, self::LETTRABLE, true), $thirdParty, $letter, Money::cents($debit), Money::cents($credit), null === $due ? null : new \DateTimeImmutable($due), $document, 'Libellé '.$document);
    }

    /** @return array{0: string, 1: string, 2: string, 3: int, 4: int, 5: ?string} */
    private static function row(EntryLineDraft $line): array
    {
        return [$line->account, $line->thirdParty, $line->label, $line->debit->cents, $line->credit->cents, $line->dueDate?->format('Y-m-d')];
    }
}
