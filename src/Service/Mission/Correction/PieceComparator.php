<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\PieceGapType;
use App\Enum\Mission\SpotOutcome;

/**
 * The pièces of the compared correction (step 2.11a; design-ux.md § 3.5, « Ce que la correction en
 * dit »), a pure function over primitives.
 *
 * - **An error the teacher slipped in** is corrected when the student's copy no longer holds the
 *   wrong value: in the read data (`reading`, the value the field holds now), or in the entries
 *   written on the pièce (`posted`, nets per « account|third party » of every entry of the student
 *   on that pièce reference) none of the nets the error alone made wrong (`wrongNets`) is found.
 *   Else it is reported when an anomaly was reported on the pièce, else missed.
 * - **The generator's faults** (a missing mention, the supplier's miscalculation…) are reported by
 *   an anomaly on the pièce, else missed.
 * - **A doublon** (the second arrival, `duplicate`) is spotted when it or its first arrival (the
 *   same number) was rejected with the anomaly « Doublon ».
 * - **A pièce reported for nothing**: an anomaly on a pièce with nothing to find, which the answer key
 *   did not set aside either (a refusal the answer key made too - a Factur-X refused on the platform,
 *   step 6.3l - agrees with it).
 * - **What became of it** against the answer key's pièces (same number read as EntryComparator
 *   reads a pièce, same arrival): set aside when posted was expected, posted when set aside was
 *   expected, still open when it was to be processed.
 * - **A pièce the answer key leaves open** (to process, in progress) and writes no entry on is outside the
 *   mission: no finding, no gap (review 9A.R1).
 *
 * @phpstan-type CheckedError array{target: string, nature: string, place: string, wrong: string, reading: ?string, wrongNets: array<string, int>}
 * @phpstan-type CheckedAnomaly array{nature: string, outcome: string}
 * @phpstan-type CheckedPiece array{id: int, number: string, duplicate: bool, state: string, anomalies: list<CheckedAnomaly>, faults: list<string>, errors: list<CheckedError>, posted: ?array<string, int>}
 * @phpstan-type ExpectedPieceState array{number: string, duplicate: bool, state: string}
 */
final class PieceComparator
{
    private const array OPEN = ['to_process', 'in_progress'];

    /**
     * @param list<ExpectedPieceState> $expected the answer key's pièces and the state the teacher left them in
     * @param list<CheckedPiece>       $pieces   the student's arrived pièces
     * @param list<string>             $entered  the documents of the answer key's entries
     */
    public static function compare(array $expected, array $pieces, array $entered = []): PieceComparison
    {
        $enteredPieces = [];
        foreach ($entered as $document) {
            $enteredPieces[EntryComparator::piece($document)] = true;
        }
        $expectedStates = [];
        foreach ($expected as $piece) {
            $expectedStates[self::arrivalKey($piece['number'], $piece['duplicate'])][] = $piece['state'];
        }
        $rejectedAsDuplicate = [];
        foreach ($pieces as $piece) {
            if ('discarded' === $piece['state'] && self::reported($piece, 'duplicate', 'reject')) {
                $rejectedAsDuplicate[EntryComparator::piece($piece['number'])] = true;
            }
        }
        $duplicated = [];
        foreach ($pieces as $piece) {
            if ($piece['duplicate']) {
                $duplicated[EntryComparator::piece($piece['number'])] = true;
            }
        }

        $findings = [];
        $gaps = [];
        foreach ($pieces as $piece) {
            $arrival = self::arrivalKey($piece['number'], $piece['duplicate']);
            $state = null === ($expectedStates[$arrival] ?? null) ? null : array_shift($expectedStates[$arrival]);
            // A pièce the answer key left to process and wrote nothing on is no work of the mission (a payroll mission played
            // on a template whose invoices wait for another one, review 9A.R1): nothing of it is counted, its slipped errors included.
            if (null !== $state && \in_array($state, self::OPEN, true) && !isset($enteredPieces[EntryComparator::piece($piece['number'])])) {
                continue;
            }
            $reported = [] !== $piece['anomalies'];
            foreach ($piece['errors'] as $error) {
                $outcome = self::corrected($error, $piece['posted']) ? SpotOutcome::Corrected : ($reported ? SpotOutcome::Reported : SpotOutcome::Missed);
                $findings[] = new PieceFinding($piece['id'], $piece['number'], PieceFinding::SLIP, $error['target'], $error['nature'], $outcome);
            }
            foreach ($piece['faults'] as $fault) {
                $findings[] = new PieceFinding($piece['id'], $piece['number'], PieceFinding::FAULT, $fault, null, $reported ? SpotOutcome::Reported : SpotOutcome::Missed);
            }
            if ($piece['duplicate']) {
                $spotted = isset($rejectedAsDuplicate[EntryComparator::piece($piece['number'])]);
                $findings[] = new PieceFinding($piece['id'], $piece['number'], PieceFinding::DUPLICATE, null, null, $spotted ? SpotOutcome::Reported : SpotOutcome::Missed);
            }

            $type = match (true) {
                null === $state => null,
                'posted' === $state && 'discarded' === $piece['state'] => PieceGapType::DiscardedWrongly,
                'discarded' === $state && 'posted' === $piece['state'] => PieceGapType::PostedWrongly,
                !\in_array($state, self::OPEN, true) && \in_array($piece['state'], self::OPEN, true) => PieceGapType::NotProcessed,
                default => null,
            };
            if (null !== $type) {
                $gaps[] = new PieceGap($piece['id'], $piece['number'], $type);
            }
            $nothingToFind = [] === $piece['errors'] && [] === $piece['faults'] && !$piece['duplicate'] && !isset($duplicated[EntryComparator::piece($piece['number'])]);
            if ($reported && $nothingToFind && 'discarded' !== $state) {
                $gaps[] = new PieceGap($piece['id'], $piece['number'], PieceGapType::ReportedWrongly);
            }
        }

        return new PieceComparison($findings, $gaps);
    }

    /**
     * @param CheckedError            $error
     * @param array<string, int>|null $posted
     */
    private static function corrected(array $error, ?array $posted): bool
    {
        if ('proposal' !== $error['place'] && null !== $error['reading'] && $error['reading'] !== $error['wrong']) {
            return true;
        }
        if ('reading' === $error['place'] || null === $posted || [] === $error['wrongNets']) {
            return false;
        }
        foreach ($error['wrongNets'] as $key => $net) {
            if (($posted[$key] ?? 0) === $net) {
                return false;
            }
        }

        return true;
    }

    /** @param CheckedPiece $piece */
    private static function reported(array $piece, string $nature, string $outcome): bool
    {
        foreach ($piece['anomalies'] as $anomaly) {
            if ($anomaly['nature'] === $nature && $anomaly['outcome'] === $outcome) {
                return true;
            }
        }

        return false;
    }

    /** A pièce's arrival: its number as EntryComparator reads a pièce, first arrival or doublon. */
    public static function arrivalKey(string $number, bool $duplicate): string
    {
        return EntryComparator::piece($number).($duplicate ? '#2' : '#1');
    }
}
