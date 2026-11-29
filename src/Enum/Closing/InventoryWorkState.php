<?php

declare(strict_types=1);

namespace App\Enum\Closing;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a cycle of the inventory stands on the dashboard (step 3.5): its entry in the books (whoever
 * wrote it, under its pièce), an entry the assistant would propose, nothing to pass, or nothing entered.
 * At « Aucun filet » a student is not told what the assistant computes: a cycle with hypotheses and no
 * entry is « À faire ».
 */
enum InventoryWorkState: string implements HasBadge
{
    case Posted = 'posted';
    case ToPost = 'to_post';
    case ToDo = 'to_do';
    case Nothing = 'nothing';
    case Empty = 'empty';

    public function label(): string
    {
        return match ($this) {
            self::Posted => 'Passée',
            self::ToPost => 'À passer',
            self::ToDo => 'À faire',
            self::Nothing => 'Rien à passer',
            self::Empty => 'Aucune donnée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Posted, self::Nothing => BadgeTone::Success,
            self::ToPost, self::ToDo => BadgeTone::Warning,
            self::Empty => BadgeTone::Neutral,
        };
    }

    /** Counted as done (« fait ») on the dashboard. */
    public function isDone(): bool
    {
        return self::Posted === $this || self::Nothing === $this;
    }

    /** Counted as left (« reste »). */
    public function isLeft(): bool
    {
        return self::ToPost === $this || self::ToDo === $this;
    }
}
