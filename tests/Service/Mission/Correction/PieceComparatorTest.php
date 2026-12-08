<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Service\Mission\Correction\PieceComparator;
use App\Service\Mission\Correction\PieceComparison;
use App\Service\Mission\Correction\PieceFinding;
use App\Service\Mission\Correction\PieceGap;
use PHPUnit\Framework\TestCase;

/**
 * The pièces of the compared correction (step 2.11a; design-ux.md § 3.5, « Ce que la correction en
 * dit »): each error the teacher slipped in spotted - corrected or reported - or missed, the
 * generator's faults and the doublons, a pièce reported for nothing, and what became of each pièce
 * against the answer key. Written test first, by hand.
 *
 * @phpstan-import-type CheckedPiece from PieceComparator
 * @phpstan-import-type CheckedError from PieceComparator
 */
final class PieceComparatorTest extends TestCase
{
    public function testAReadingErrorIsCorrectedWhenTheFieldNoLongerHoldsTheWrongValue(): void
    {
        // The teacher slipped 10 % for 20 % in the read data only.
        $error = self::error('vat.0.rate', 'vat_rate', 'reading', '10', '20', []);

        self::assertSame(['corrected'], self::outcomes(self::compare([self::piece(errors: [$error])])));
        $kept = self::error('vat.0.rate', 'vat_rate', 'reading', '10', '10', []);
        self::assertSame(['missed'], self::outcomes(self::compare([self::piece(errors: [$kept])])));
        self::assertSame(['reported'], self::outcomes(self::compare([self::piece(errors: [$kept], anomalies: [['other', 'post_with_reserve']])])));
    }

    public function testAnErrorOfTheEntryIsCorrectedWhenThePostedEntryDoesNotTakeItUp(): void
    {
        // 607000 slipped for 601000 on the proposal's first line.
        $error = self::error('line.0.account', 'account', 'proposal', '607000', null, ['607000|' => 100000, '601000|' => 0]);
        $right = ['601000|' => 100000, '445660|' => 20000, '401000|F0001' => -120000];
        $wrong = ['607000|' => 100000, '445660|' => 20000, '401000|F0001' => -120000];

        self::assertSame(['corrected'], self::outcomes(self::compare([self::piece(errors: [$error], posted: $right)])));
        self::assertSame(['missed'], self::outcomes(self::compare([self::piece(errors: [$error], posted: $wrong)])));
        // Not posted, nothing reported: missed.
        self::assertSame(['missed'], self::outcomes(self::compare([self::piece(errors: [$error])])));
    }

    public function testAnErrorInBothIsSpottedByEitherSide(): void
    {
        // Total TTC read 1 020,00 for 1 200,00, and the supplier's line followed.
        $readingFixed = self::error('totalIncludingTax', 'amount', 'both', '102000', '120000', ['401000|F0001' => -102000]);
        $entryFixed = self::error('totalIncludingTax', 'amount', 'both', '102000', '102000', ['401000|F0001' => -102000]);
        $right = ['601000|' => 100000, '445660|' => 20000, '401000|F0001' => -120000];

        self::assertSame(['corrected'], self::outcomes(self::compare([self::piece(errors: [$readingFixed], posted: ['401000|F0001' => -102000, '601000|' => 82000, '445660|' => 20000])])));
        self::assertSame(['corrected'], self::outcomes(self::compare([self::piece(errors: [$entryFixed], posted: $right)])));
    }

    public function testTheGeneratorsFaultsAreReportedOrMissed(): void
    {
        $faulty = self::piece(faults: ['missing_mention', 'vat_miscalculated']);

        self::assertSame(['missed', 'missed'], self::outcomes(self::compare([$faulty])));
        $reported = self::piece(faults: ['missing_mention', 'vat_miscalculated'], anomalies: [['missing_mention', 'reject']], state: 'discarded');
        self::assertSame(['reported', 'reported'], self::outcomes(self::compare([$reported])));
    }

    public function testADoublonIsSpottedWhenOneOfTheTwoIsRejectedAsADoublon(): void
    {
        $first = self::piece(id: 1, state: 'posted');
        $second = self::piece(id: 2, duplicate: true, state: 'posted');
        self::assertSame([['duplicate', 2, 'missed']], self::findings(self::compare([$first, $second])));

        $rejected = self::piece(id: 2, duplicate: true, state: 'discarded', anomalies: [['duplicate', 'reject']]);
        self::assertSame([['duplicate', 2, 'reported']], self::findings(self::compare([$first, $rejected])));
        // The first arrival rejected instead: spotted all the same.
        $firstRejected = self::piece(id: 1, state: 'discarded', anomalies: [['duplicate', 'reject']]);
        self::assertSame([['duplicate', 2, 'reported']], self::findings(self::compare([$firstRejected, self::piece(id: 2, duplicate: true, state: 'posted')])));
        // Rejected for another reason: not the doublon spotted.
        $other = self::piece(id: 2, duplicate: true, state: 'discarded', anomalies: [['other', 'reject']]);
        self::assertSame([['duplicate', 2, 'missed']], self::findings(self::compare([$first, $other])));
    }

    public function testAPieceReportedForNothing(): void
    {
        $clean = self::piece(anomalies: [['miscalculation', 'post_with_reserve']], state: 'posted');

        self::assertSame([[1, 'FA-1', 'reported_wrongly']], self::gaps(self::compare([$clean])));
        // A pièce with an error to find is never reported wrongly.
        $error = self::error('vat.0.rate', 'vat_rate', 'reading', '10', '10', []);
        self::assertSame([], self::gaps(self::compare([self::piece(errors: [$error], anomalies: [['other', 'reject']], state: 'discarded')])));
        // Set aside like the answer key did (a Factur-X refused on the platform by both): not reported wrongly.
        $refused = self::piece(anomalies: [['other', 'reject']], state: 'discarded');
        self::assertSame([], self::gaps(PieceComparator::compare([['number' => 'FA-1', 'duplicate' => false, 'state' => 'discarded']], [$refused])));
        self::assertSame([[1, 'FA-1', 'discarded_wrongly'], [1, 'FA-1', 'reported_wrongly']], self::gaps(PieceComparator::compare([['number' => 'FA-1', 'duplicate' => false, 'state' => 'posted']], [$refused])));
    }

    public function testWhatBecameOfEachPieceAgainstTheAnswerKey(): void
    {
        $expected = [
            ['number' => 'FA-1', 'duplicate' => false, 'state' => 'posted'],
            ['number' => 'FA-2', 'duplicate' => false, 'state' => 'posted'],
            ['number' => 'FA-2', 'duplicate' => true, 'state' => 'discarded'],
            ['number' => 'FA-3', 'duplicate' => false, 'state' => 'to_process'],
        ];
        $pieces = [
            self::piece(id: 1, number: 'fa 1', state: 'discarded', anomalies: [['other', 'reject']]),
            self::piece(id: 2, number: 'FA-2', state: 'in_progress'),
            self::piece(id: 3, number: 'FA-2', duplicate: true, state: 'posted'),
            self::piece(id: 4, number: 'FA-3', state: 'to_process'),
        ];

        self::assertSame([
            [1, 'fa 1', 'discarded_wrongly'],
            [1, 'fa 1', 'reported_wrongly'],
            [2, 'FA-2', 'not_processed'],
            [3, 'FA-2', 'posted_wrongly'],
        ], self::gaps(PieceComparator::compare($expected, $pieces)));
    }

    /**
     * Review 9A.R1: a payroll mission played on the first template, whose five invoices of April wait « à traiter » with
     * the errors of lot 2's mission slipped into them - the answer key leaves them open, so they count for nothing.
     */
    public function testAPieceTheAnswerKeyLeavesOpenIsOutsideTheMission(): void
    {
        $error = self::error('vat.0.rate', 'vat_rate', 'reading', '10', '10', []);
        $open = self::piece(id: 1, number: 'F26-0118', state: 'to_process', errors: [$error], faults: ['missing_mention'], anomalies: [['other', 'post_with_reserve']]);

        $result = PieceComparator::compare([['number' => 'F26-0118', 'duplicate' => false, 'state' => 'to_process']], [$open]);
        self::assertSame([], self::findings($result));
        self::assertSame([], self::gaps($result));
        self::assertSame(0, $result->toFind());
        // Posted by the answer key: the same pièce is the mission's, its error and its fault reported by the anomaly.
        self::assertSame(['reported', 'reported'], self::outcomes(PieceComparator::compare([['number' => 'F26-0118', 'duplicate' => false, 'state' => 'posted']], [$open])));

        // Left open but entered by hand in the answer key (its entry carries the number): the mission's too.
        self::assertSame(['reported', 'reported'], self::outcomes(PieceComparator::compare([['number' => 'F26-0118', 'duplicate' => false, 'state' => 'to_process']], [$open], ['f26 0118'])));
    }

    public function testTheCountOfErrorsToFind(): void
    {
        $error = self::error('vat.0.rate', 'vat_rate', 'reading', '10', '20', []);
        $kept = self::error('totalVat', 'amount', 'reading', '10000', '10000', []);
        $result = self::compare([
            self::piece(id: 1, errors: [$error, $kept], state: 'posted'),
            self::piece(id: 2, number: 'FA-2', faults: ['wrong_total']),
        ]);

        self::assertSame(3, $result->toFind());
        self::assertSame(1, $result->spotted());
    }

    /**
     * @param list<array{0: string, 1: string}> $anomalies
     * @param list<string>                      $faults
     * @param list<CheckedError>                $errors
     * @param array<string, int>|null           $posted
     *
     * @return CheckedPiece
     */
    private static function piece(int $id = 1, string $number = 'FA-1', bool $duplicate = false, string $state = 'in_progress', array $anomalies = [], array $faults = [], array $errors = [], ?array $posted = null): array
    {
        return [
            'id' => $id,
            'number' => $number,
            'duplicate' => $duplicate,
            'state' => $state,
            'anomalies' => array_map(static fn (array $anomaly): array => ['nature' => $anomaly[0], 'outcome' => $anomaly[1]], $anomalies),
            'faults' => $faults,
            'errors' => $errors,
            'posted' => $posted,
        ];
    }

    /**
     * @param array<string, int> $wrongNets
     *
     * @return CheckedError
     */
    private static function error(string $target, string $nature, string $place, string $wrong, ?string $reading, array $wrongNets): array
    {
        return ['target' => $target, 'nature' => $nature, 'place' => $place, 'wrong' => $wrong, 'reading' => $reading, 'wrongNets' => $wrongNets];
    }

    /** @param list<CheckedPiece> $pieces */
    private static function compare(array $pieces): PieceComparison
    {
        return PieceComparator::compare([], $pieces);
    }

    /** @return list<string> */
    private static function outcomes(PieceComparison $result): array
    {
        return array_map(static fn (PieceFinding $finding): string => $finding->outcome->value, $result->findings);
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private static function findings(PieceComparison $result): array
    {
        return array_map(static fn (PieceFinding $finding): array => [$finding->kind, $finding->piece, $finding->outcome->value], $result->findings);
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private static function gaps(PieceComparison $result): array
    {
        return array_map(static fn (PieceGap $gap): array => [$gap->piece, $gap->number, $gap->type->value], $result->gaps);
    }
}
