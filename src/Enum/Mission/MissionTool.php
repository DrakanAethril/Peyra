<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * Where a mission is played (lot 8, conception § 15): in Peyra, or on Sage - the students read the
 * pièces in their copy, enter in Sage and deposit its FEC, which a Sage deposit turns into a
 * read-only dossier the correction compares.
 */
enum MissionTool: string
{
    case Peyra = 'peyra';
    case Sage = 'sage';

    public function label(): string
    {
        return match ($this) {
            self::Peyra => 'Mission réalisée dans Peyra',
            self::Sage => 'Mission réalisée sur Sage',
        };
    }

    /** « dans Peyra », « sur Sage ». */
    public function where(): string
    {
        return match ($this) {
            self::Peyra => 'dans Peyra',
            self::Sage => 'sur Sage',
        };
    }
}
