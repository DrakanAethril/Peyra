<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Enum\Mission\GapType;
use App\Service\Mission\Correction\EntryComparator;
use App\Service\Mission\Correction\EntryComparison;
use App\Service\Mission\Correction\Gap;
use PHPUnit\Framework\TestCase;

/**
 * The compared correction of entries (step 2.11a, conception § 6), a pure function written test
 * first: expected entries × the student's entries → typed gaps. Each case is written by hand; the
 * amounts are a purchase of 1 000,00 HT, 200,00 of VAT, 1 200,00 TTC from supplier F0001.
 */
final class EntryComparatorTest extends TestCase
{
    public function testTheSameEntryWrittenInAnotherOrderWithOtherLabelsIsConforming(): void
    {
        $student = [
            7 => self::entry('ACH', '2026-03-20', 'fa-2603 0112', [['401000', 'F0001', 0, 120000, 'Fournisseur'], ['445660', null, 20000, 0, 'tva'], ['601000', null, 100000, 0, 'achats bois']]),
        ];

        $result = self::compare([self::purchase()], $student);

        self::assertSame([], $result->gaps);
        self::assertSame([[0, [7], 'piece']], self::pairs($result));
        self::assertSame(1, $result->conformingCount());
    }

    public function testAWrongAccountIsAnAccountGap(): void
    {
        $student = [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['607000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]])];

        $gaps = self::compare([self::purchase()], $student)->gaps;

        self::assertSame([['account', 0, [3], '601000', null, '601000', '607000']], self::rows($gaps));
    }

    public function testAnEquivalentAccountIsAccepted(): void
    {
        $student = [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['607000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]])];

        $result = self::compare([self::purchase()], $student, [['601000', '607000']]);

        self::assertSame([], $result->gaps);
    }

    public function testAWrongAmountAndAWrongSide(): void
    {
        // VAT read at 10 %: 100,00 instead of 200,00, the supplier's line follows (1 100,00).
        $amount = [4 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 10000, 0], ['401000', 'F0001', 0, 110000]])];
        self::assertSame([
            ['amount', 0, [4], '445660', null, '20000', '10000'],
            ['amount', 0, [4], '401000', 'F0001', '-120000', '-110000'],
        ], self::rows(self::compare([self::purchase()], $amount)->gaps));

        // Everything on the wrong side: three side gaps.
        $side = [4 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 0, 100000], ['445660', null, 0, 20000], ['401000', 'F0001', 120000, 0]])];
        self::assertSame(['side', 'side', 'side'], self::types(self::compare([self::purchase()], $side)->gaps));
    }

    public function testAWrongThirdPartyIsAThirdPartyGap(): void
    {
        $student = [5 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0002', 0, 120000]])];

        self::assertSame([['third_party', 0, [5], '401000', 'F0001', 'F0001', 'F0002']], self::rows(self::compare([self::purchase()], $student)->gaps));
    }

    public function testTheJournalAndTheDateOutsideTheWindow(): void
    {
        $student = [6 => self::entry('OD', '2026-03-31', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]])];

        self::assertSame([
            ['journal', 0, [6], null, null, 'ACH', 'OD'],
            ['date', 0, [6], null, null, '2026-03-20', '2026-03-31'],
        ], self::rows(self::compare([self::purchase()], $student)->gaps));
        // Eleven days late, within a window of eleven: the date is accepted.
        self::assertSame(['journal'], self::types(self::compare([self::purchase()], $student, [], 11)->gaps));
        self::assertSame(['journal', 'date'], self::types(self::compare([self::purchase()], $student, [], 10)->gaps));
    }

    public function testAnEntrySplitInTwoOnTheSamePieceIsOneEntry(): void
    {
        // The VAT written apart, on its own entry of the same pièce, the supplier's line cut in two.
        $student = [
            8 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['401000', 'F0001', 0, 100000]]),
            9 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['445660', null, 20000, 0], ['401000', 'F0001', 0, 20000]]),
        ];

        $result = self::compare([self::purchase()], $student);

        self::assertSame([], $result->gaps);
        self::assertSame([[0, [8, 9], 'piece']], self::pairs($result));
    }

    public function testAReversedEntryRewrittenCancelsOut(): void
    {
        // The student validated a wrong account, reversed it, and wrote it again right.
        $wrong = [['607000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]];
        $student = [
            1 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', $wrong),
            2 => self::entry('ACH', '2026-03-21', 'FA-2603-0112', [['607000', null, 0, 100000], ['445660', null, 0, 20000], ['401000', 'F0001', 120000, 0]]),
            3 => self::entry('ACH', '2026-03-21', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]]),
        ];

        self::assertSame([], self::compare([self::purchase()], $student, [], 1)->gaps);
    }

    public function testAMissingEntryAndAnEntryInExcess(): void
    {
        $fees = self::entry('BQ', '2026-03-31', 'RLV3-12', [['627000', null, 1250, 0], ['512100', null, 0, 1250]]);
        $student = [11 => self::entry('BQ', '2026-03-31', 'RLV3-14', [['661600', null, 3400, 0], ['512100', null, 0, 3400]])];

        $result = self::compare([self::purchase(), $fees], $student);

        self::assertSame([
            ['missing_entry', 0, [], null, null, null, null],
            ['missing_entry', 1, [], null, null, null, null],
            ['extra_entry', null, [11], null, null, null, null],
        ], self::rows($result->gaps));
        self::assertSame(0, $result->conformingCount());
    }

    public function testWithoutThePieceTheThirdPartyAndTheAmountPair(): void
    {
        // The pièce typed wrong; the supplier and the total find the entry (the nearest date first).
        $student = [
            21 => self::entry('ACH', '2026-03-02', 'FA0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]]),
            22 => self::entry('ACH', '2026-03-19', 'FA112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]]),
        ];

        $result = self::compare([self::purchase()], $student, [], 3);

        self::assertSame([[0, [22], 'third_party_amount']], self::pairs($result));
        self::assertSame([['extra_entry', null, [21], null, null, null, null]], self::rows($result->gaps));
    }

    public function testWithoutThirdPartyTheJournalMustAgree(): void
    {
        $fees = self::entry('BQ', '2026-03-31', 'RLV3-12', [['627000', null, 1250, 0], ['512100', null, 0, 1250]]);
        $elsewhere = [4 => self::entry('OD', '2026-03-31', 'X', [['627000', null, 1250, 0], ['512100', null, 0, 1250]])];
        $bank = [4 => self::entry('BQ', '2026-03-30', 'X', [['627000', null, 1250, 0], ['512100', null, 0, 1250]])];

        self::assertSame(['missing_entry', 'extra_entry'], self::types(self::compare([$fees], $elsewhere)->gaps));
        self::assertSame([], self::compare([$fees], $bank, [], 1)->gaps);
    }

    public function testAnOptionalLineMayBeMissing(): void
    {
        // The expected entry carries a rounding line of 0,01 the teacher made optional; 658 absorbs it.
        $expected = self::entry('ACH', '2026-03-20', 'FA-1', [['601000', null, 100000, 0], ['658000', null, 1, 0, '', true], ['401000', 'F0001', 0, 100001]]);
        $without = [1 => self::entry('ACH', '2026-03-20', 'FA-1', [['601000', null, 100001, 0], ['401000', 'F0001', 0, 100001]])];
        $with = [1 => self::entry('ACH', '2026-03-20', 'FA-1', [['601000', null, 100000, 0], ['658000', null, 1, 0], ['401000', 'F0001', 0, 100001]])];

        // Without it the 601 differs by the centime: an amount gap, never a missing line.
        self::assertSame([['amount', 0, [1], '601000', null, '100000', '100001']], self::rows(self::compare([$expected], $without)->gaps));
        self::assertSame([], self::compare([$expected], $with)->gaps);

        // A line optional and absent, the rest whole: nothing to say.
        $fees = self::entry('BQ', '2026-03-31', 'R1', [['627000', null, 1000, 0], ['445660', null, 200, 0, '', true], ['512100', null, 0, 1200]]);
        $noVat = [2 => self::entry('BQ', '2026-03-31', 'R1', [['627000', null, 1200, 0], ['512100', null, 0, 1200]])];
        self::assertSame(['amount'], self::types(self::compare([$fees], $noVat)->gaps));
        $wholeCharge = [2 => self::entry('BQ', '2026-03-31', 'R1', [['627000', null, 1000, 0], ['512100', null, 0, 1000]])];
        self::assertSame(['amount'], self::types(self::compare([$fees], $wholeCharge)->gaps), 'the bank line still differs');
    }

    public function testAMissingLineAndALineInExcess(): void
    {
        $student = [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['401000', 'F0001', 0, 120000], ['606300', null, 20000, 0]])];

        // 445660 (200,00) is missing; 606300 (200,00) has the same net but another account: an account gap.
        self::assertSame([['account', 0, [3], '445660', null, '445660', '606300']], self::rows(self::compare([self::purchase()], $student)->gaps));

        $twoMore = [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 125000], ['622600', null, 5000, 0]])];
        self::assertSame([
            ['amount', 0, [3], '401000', 'F0001', '-120000', '-125000'],
            ['extra_line', 0, [3], '622600', null, null, '5000'],
        ], self::rows(self::compare([self::purchase()], $twoMore)->gaps));

        $short = [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['401000', 'F0001', 0, 100000]])];
        self::assertSame([
            ['missing_line', 0, [3], '445660', null, '20000', null],
            ['amount', 0, [3], '401000', 'F0001', '-120000', '-100000'],
        ], self::rows(self::compare([self::purchase()], $short)->gaps));
    }

    public function testTwoExpectedEntriesOnOnePiecePairOneToOne(): void
    {
        // An invoice and its payment share the pièce: each finds its own by journal.
        $payment = self::entry('BQ', '2026-03-28', 'FA-2603-0112', [['401000', 'F0001', 120000, 0], ['512100', null, 0, 120000]]);
        $student = [
            30 => self::entry('BQ', '2026-03-28', 'FA-2603-0112', [['512100', null, 0, 120000], ['401000', 'F0001', 120000, 0]]),
            31 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]]),
        ];

        $result = self::compare([self::purchase(), $payment], $student);

        self::assertSame([], $result->gaps);
        self::assertSame([[0, [31], 'piece'], [1, [30], 'piece']], self::pairs($result));
    }

    public function testTheSignatureGroupsTheSameErrorAcrossStudents(): void
    {
        $one = self::compare([self::purchase()], [3 => self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['607000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]])]);
        $two = self::compare([self::purchase()], [9 => self::entry('ACH', '2026-03-21', 'fa-2603-0112', [['445660', null, 20000, 0], ['607000', null, 100000, 0], ['401000', 'F0001', 0, 120000]])], [], 2);

        self::assertSame($one->gaps[0]->signature(), $two->gaps[0]->signature());
    }

    /** The reference purchase: FA-2603-0112 of 20/03/2026, 1 000,00 HT + 200,00 VAT from F0001. */
    private static function purchase(): array
    {
        return self::entry('ACH', '2026-03-20', 'FA-2603-0112', [['601000', null, 100000, 0], ['445660', null, 20000, 0], ['401000', 'F0001', 0, 120000]]);
    }

    /**
     * @param list<array{0: string, 1: ?string, 2: int, 3: int, 4?: string, 5?: bool}> $lines
     *
     * @return array{journal: string, date: string, document: string, label: string, lines: list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional: bool}>}
     */
    private static function entry(string $journal, string $date, string $document, array $lines): array
    {
        return [
            'journal' => $journal,
            'date' => $date,
            'document' => $document,
            'label' => 'Libellé',
            'lines' => array_map(static fn (array $line): array => ['account' => $line[0], 'thirdParty' => $line[1], 'label' => $line[4] ?? '', 'debit' => $line[2], 'credit' => $line[3], 'optional' => $line[5] ?? false], $lines),
        ];
    }

    /**
     * @param list<array{journal: string, date: string, document: string, label: string, lines: list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional: bool}>}> $expected
     * @param array<int, array{journal: string, date: string, document: string, label: string, lines: list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional: bool}>}> $submitted
     * @param list<list<string>> $equivalent
     */
    private static function compare(array $expected, array $submitted, array $equivalent = [], int $window = 0): EntryComparison
    {
        return EntryComparator::compare($expected, $submitted, $equivalent, $window);
    }

    /**
     * @param list<Gap> $gaps
     *
     * @return list<array{0: string, 1: ?int, 2: list<int>, 3: ?string, 4: ?string, 5: ?string, 6: ?string}>
     */
    private static function rows(array $gaps): array
    {
        return array_map(static fn (Gap $gap): array => [$gap->type->value, $gap->entry, $gap->submitted, $gap->account, $gap->thirdParty, $gap->expected, $gap->found], $gaps);
    }

    /**
     * @param list<Gap> $gaps
     *
     * @return list<string>
     */
    private static function types(array $gaps): array
    {
        return array_map(static fn (Gap $gap): string => $gap->type->value, $gaps);
    }

    /** @return list<array{0: int, 1: list<int>, 2: string}> */
    private static function pairs(EntryComparison $result): array
    {
        $rows = [];
        foreach ($result->matches as $match) {
            $rows[] = [$match->entry, $match->submitted, $match->by];
        }

        return $rows;
    }

    public function testGapTypesAreNamedInFrench(): void
    {
        self::assertSame('Compte', GapType::Account->label());
        self::assertSame('Écriture manquante', GapType::MissingEntry->label());
    }
}
