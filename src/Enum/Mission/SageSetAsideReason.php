<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * Why an entry of a Sage export is set aside by its deposit - never mended, always named
 * (conception § 15): the correction counts it missing, and the teacher and the student read why.
 */
enum SageSetAsideReason: string
{
    case Unbalanced = 'unbalanced';
    case OutsideExercises = 'outside_exercises';
    case ClosedPeriod = 'closed_period';
    case NoCorrespondence = 'no_correspondence';
    /** Refused by the rules every entry of the Ledger obeys (EntryRules), its sentence kept. */
    case Refused = 'refused';

    public function label(): string
    {
        return match ($this) {
            self::Unbalanced => 'Non équilibrée',
            self::OutsideExercises => 'Hors des exercices',
            self::ClosedPeriod => 'Période close',
            self::NoCorrespondence => 'Sans correspondance',
            self::Refused => 'Refusée par les règles d’écriture',
        };
    }
}
