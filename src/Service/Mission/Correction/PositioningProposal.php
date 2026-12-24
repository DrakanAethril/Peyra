<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\PositioningLevel;

/**
 * The positioning the tool proposes for a copy (step 2.11b; conception § 6: « le résultat propose
 * un positionnement par activité du référentiel ; l'enseignant décide »), a pure function. The
 * answer key's entries are not tied to an activity, so one level is proposed for every activity the
 * mission aims at, read on the share of what was to do that is right: the expected entries written
 * without a gap and the errors to find that were found, over those two counts plus every entry in
 * excess and every pièce gap (each one a thing done wrong that no expected count holds). From 90 %
 * Maîtrisé, from 70 % Acquis, from 40 % En cours d'acquisition, else Non acquis; nothing to judge
 * (no answer key entry, nothing to find) proposes nothing.
 */
final class PositioningProposal
{
    public static function propose(int $expected, int $conforming, int $toFind, int $spotted, int $extraEntries, int $pieceGaps): ?PositioningLevel
    {
        $units = $expected + $toFind + $extraEntries + $pieceGaps;
        if (0 === $expected + $toFind) {
            return null;
        }
        $rate = ($conforming + $spotted) / $units;

        return match (true) {
            $rate >= 0.9 => PositioningLevel::Mastered,
            $rate >= 0.7 => PositioningLevel::Acquired,
            $rate >= 0.4 => PositioningLevel::Acquiring,
            default => PositioningLevel::NotAcquired,
        };
    }

    /**
     * With the electronic invoicing (step 6.3j2), for the activities of P1 and P3: each invoice, answer and
     * period expected is one thing to do more, each gap on what the answer key did not hold one thing done
     * wrong more.
     */
    public static function withEInvoicing(DossierComparison $comparison, EInvoicingComparison $einvoicing): ?PositioningLevel
    {
        return self::propose(
            $comparison->entries->expectedCount + $einvoicing->expectedCount(),
            $comparison->entries->conformingCount() + $einvoicing->conformingCount(),
            $comparison->pieces->toFind(),
            $comparison->pieces->spotted(),
            \count($comparison->entries->extraEntries()) + $einvoicing->extraCount(),
            \count($comparison->pieces->gaps),
        );
    }

    /**
     * With the payroll compared (review 9A.R1), for the activities of P4: each level, trial period, notice and indemnity
     * the answer key carried is one thing to do more, conforming when no gap is on it. So is each filing it expects on the
     * social portal (step 13.5); one beyond them, or rejected, weighs nothing.
     */
    public static function withPayroll(DossierComparison $comparison, ?PayrollComparison $payroll, ?SocialFilingComparison $social = null): ?PositioningLevel
    {
        return self::propose(
            $comparison->entries->expectedCount + ($payroll->expectedCount ?? 0) + ($social?->expectedCount() ?? 0),
            $comparison->entries->conformingCount() + ($payroll->conformingCount ?? 0) + ($social?->conformingCount() ?? 0),
            $comparison->pieces->toFind(),
            $comparison->pieces->spotted(),
            \count($comparison->entries->extraEntries()),
            \count($comparison->pieces->gaps),
        );
    }

    /**
     * The one level a list of copies shows when the proposal differs by activity (review 9A.R2): the lowest of them, the
     * cautious reading; null when no activity is proposed one.
     *
     * @param iterable<?PositioningLevel> $levels
     */
    public static function lowest(iterable $levels): ?PositioningLevel
    {
        $lowest = null;
        foreach ($levels as $level) {
            if (null !== $level && (null === $lowest || $level->value < $lowest->value)) {
                $lowest = $level;
            }
        }

        return $lowest;
    }

    public static function of(DossierComparison $comparison): ?PositioningLevel
    {
        return self::propose(
            $comparison->entries->expectedCount,
            $comparison->entries->conformingCount(),
            $comparison->pieces->toFind(),
            $comparison->pieces->spotted(),
            \count($comparison->entries->extraEntries()),
            \count($comparison->pieces->gaps),
        );
    }
}
