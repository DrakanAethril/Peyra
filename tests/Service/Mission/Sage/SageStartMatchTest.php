<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Service\Accounting\Fec\Import\FecImportEntry;
use App\Service\Accounting\Fec\Import\FecImportLine;
use App\Service\Mission\Sage\SageStartMatch;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * « Le départ » of a Sage deposit on entries written by hand: an opening balance of 1 000,00 in
 * bank against 600,00 of capital and 400,00 owed to the Scierie (F0001), a purchase of 100,00 from
 * it entered twice in the copy under two pièces, and February's 250,00 the export does not carry.
 *
 * @phpstan-import-type CopyEntry from SageStartMatch
 */
final class SageStartMatchTest extends TestCase
{
    public function testTheOpeningBalanceSplitOtherwiseIsPresentAsABlockAndThePieceDecidesBetweenTwoCandidates(): void
    {
        $entries = [
            $this->entry('AN', '2026-01-01', 'RAN-A', [['512100', '', 100_000, 0], ['101300', '', 0, 100_000]]),
            $this->entry('AN', '2026-01-01', 'RAN-B', [['101300', '', 40_000, 0], ['401000', 'F0001', 0, 40_000]]),
            $this->entry('ACH', '2026-01-05', 'f2 ', [['601000', '', 10_000, 0], ['401000', 'F0001', 0, 10_000]]),
            $this->entry('ACH', '2026-04-01', 'F9', [['601000', '', 5_000, 0], ['401000', 'F0001', 0, 5_000]]),
        ];

        $split = SageStartMatch::split($entries, $this->copy(), SageFiles::plan());

        self::assertSame([0, 1, 2], $split->present);
        self::assertSame([3], $split->added);
        // F1 is left: F2 took the purchase, by its pièce read without case.
        self::assertSame([2, 4], $split->absent);
    }

    public function testAnOpeningBalanceWhoseSumDiffersIsPairedEntryByEntry(): void
    {
        $entries = [
            $this->entry('AN', '2026-01-01', 'AN-1', [['512100', '', 100_000, 0], ['101300', '', 0, 60_000], ['401000', 'F0001', 0, 40_000]]),
            $this->entry('AN', '2026-01-01', 'AN-2', [['512100', '', 5_000, 0], ['101300', '', 0, 5_000]]),
        ];

        $split = SageStartMatch::split($entries, $this->copy(), SageFiles::plan());

        self::assertSame([0], $split->present);
        self::assertSame([1], $split->added);
        self::assertSame([2, 3, 4], $split->absent);
    }

    public function testAnEntryOfTheStartEnteredTwiceIsPresentOnceAndAddedTheSecondTime(): void
    {
        $purchase = [['601000', '', 10_000, 0], ['401000', 'F0001', 0, 10_000]];
        $copy = $this->copy();
        unset($copy[3]);

        $split = SageStartMatch::split([
            $this->entry('ACH', '2026-01-05', 'F1', $purchase),
            $this->entry('ACH', '2026-01-05', 'F1', $purchase),
            // Another day, another journal, another amount: none of them is the purchase.
            $this->entry('ACH', '2026-01-06', 'F1', $purchase),
            $this->entry('OD', '2026-01-05', 'F1', $purchase),
            $this->entry('ACH', '2026-01-05', 'F1', [['601000', '', 10_001, 0], ['401000', 'F0001', 0, 10_001]]),
            // Another supplier on the collective.
            $this->entry('ACH', '2026-01-05', 'F1', [['601000', '', 10_000, 0], ['401000', 'F0002', 0, 10_000]]),
        ], $copy, SageFiles::plan());

        self::assertSame([0], $split->present);
        self::assertSame([1, 2, 3, 4, 5], $split->added);
        self::assertSame([1, 4], $split->absent);
    }

    public function testAnEntryOfAnExerciseTheExportDoesNotReachIsNotAbsent(): void
    {
        // The copy carries the reprise of 2025, a closed exercise; Sage exports 2026 alone.
        $copy = $this->copy();
        $copy[5] = $this->row('OD', '2025-12-31', 'REPRISE-2025', [['512100', null, 100_000, 0], ['101300', null, 0, 100_000]]);

        $split = SageStartMatch::split([
            $this->entry('ACH', '2026-01-05', 'F1', [['601000', '', 10_000, 0], ['401000', 'F0001', 0, 10_000]]),
        ], $copy, SageFiles::plan());

        self::assertSame([0], $split->present);
        self::assertSame([1, 3, 4], $split->absent, 'The reprise of 2025 is not missing from an export of 2026.');
    }

    public function testAThirdPartyOnAnAccountThatIsNotCollectiveIsNotCounted(): void
    {
        // The partner's current account: the copy names the partner kept on 455100, the FEC does not.
        $copy = [7 => $this->row('BQ1', '2026-02-10', 'APPORT', [['512100', null, 150_000, 0], ['455100', 'A0001', 0, 150_000]])];

        $split = SageStartMatch::split([$this->entry('BQ1', '2026-02-10', 'APPORT', [['512100', '', 150_000, 0], ['455100', '', 0, 150_000]])], $copy, SageFiles::plan());

        self::assertSame([[0], [], []], [$split->present, $split->added, $split->absent]);
    }

    /** @return array<int, CopyEntry> */
    private function copy(): array
    {
        return [
            1 => $this->row('AN', '2026-01-01', 'AN-2026-001', [['512100', null, 100_000, 0], ['101300', null, 0, 60_000], ['401000', 'F0001', 0, 40_000]]),
            2 => $this->row('ACH', '2026-01-05', 'F1', [['601000', null, 10_000, 0], ['401000', 'F0001', 0, 10_000]]),
            3 => $this->row('ACH', '2026-01-05', 'F2', [['401000', 'F0001', 0, 6_000], ['601000', null, 10_000, 0], ['401000', 'F0001', 0, 4_000]]),
            4 => $this->row('ACH', '2026-02-03', 'F3', [['601000', null, 25_000, 0], ['401000', 'F0001', 0, 25_000]]),
        ];
    }

    /**
     * @param list<array{string, ?string, int, int}> $lines
     *
     * @return CopyEntry
     */
    private function row(string $journal, string $day, string $document, array $lines): array
    {
        return [
            'journal' => $journal,
            'date' => $day,
            'document' => $document,
            'label' => $document,
            'state' => 'validated',
            'lines' => array_map(static fn (array $line): array => ['account' => $line[0], 'thirdParty' => $line[1], 'label' => '', 'debit' => $line[2], 'credit' => $line[3]], $lines),
        ];
    }

    /** @param list<array{string, string, int, int}> $lines */
    private function entry(string $journal, string $day, string $document, array $lines): FecImportEntry
    {
        return new FecImportEntry($journal, new \DateTimeImmutable($day), $document, $document, array_map(
            static fn (array $line): FecImportLine => new FecImportLine(2, $line[0], $line[1], '', Money::cents($line[2]), Money::cents($line[3])),
            $lines,
        ), 2);
    }
}
