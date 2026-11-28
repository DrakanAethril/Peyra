<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * What became of a pièce against the answer key (step 2.11a): set aside when it was to be posted,
 * posted when it was to be set aside (a doublon), left open when it was to be processed, or an
 * anomaly reported on a pièce that had nothing to find.
 */
enum PieceGapType: string
{
    case DiscardedWrongly = 'discarded_wrongly';
    case PostedWrongly = 'posted_wrongly';
    case NotProcessed = 'not_processed';
    case ReportedWrongly = 'reported_wrongly';

    public function label(): string
    {
        return match ($this) {
            self::DiscardedWrongly => 'Pièce écartée à tort',
            self::PostedWrongly => 'Pièce comptabilisée à tort',
            self::NotProcessed => 'Pièce non traitée',
            self::ReportedWrongly => 'Anomalie signalée à tort',
        };
    }
}
