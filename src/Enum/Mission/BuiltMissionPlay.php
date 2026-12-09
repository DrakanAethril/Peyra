<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * Where the answer key of a mission created through the connector stands while Peyra plays it in the background
 * (conception § 17.13.2, step 10.16b): to play, or stopped on a refusal (said on the mission). Null on the mission once
 * played, and for a mission written at the screen or installed by a construction.
 */
enum BuiltMissionPlay: string
{
    case Waiting = 'waiting';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Corrigé en cours de jeu par Peyra',
            self::Failed => 'Le jeu du corrigé a échoué',
        };
    }
}
