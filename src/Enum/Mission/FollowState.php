<?php

declare(strict_types=1);

namespace App\Enum\Mission;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** Where a dossier stands in the live follow-up of a mission (step 2.10; design-ux.md § 4.10). */
enum FollowState: string implements HasBadge
{
    /** Its dossier is still being brought to the mission's start (review 12.R): nobody can begin. */
    case Preparing = 'preparing';
    case Blocked = 'blocked';
    case InProgress = 'in_progress';
    case NotStarted = 'not_started';
    case Submitted = 'submitted';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'En préparation',
            self::Blocked => 'Bloqué',
            self::InProgress => 'En cours',
            self::NotStarted => 'Pas commencée',
            self::Submitted => 'Rendue',
        };
    }

    /** The filter chip's words (« Bloqués · 1 »). */
    public function filterLabel(): string
    {
        return match ($this) {
            self::Preparing => 'En préparation',
            self::Blocked => 'Bloqués',
            self::InProgress => 'En cours',
            self::NotStarted => 'Pas commencées',
            self::Submitted => 'Rendues',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Blocked => BadgeTone::Danger,
            self::Preparing, self::InProgress => BadgeTone::Info,
            self::NotStarted => BadgeTone::Neutral,
            self::Submitted => BadgeTone::Success,
        };
    }
}
