<?php

declare(strict_types=1);

namespace App\Enum\Exam;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * What an exam session is (lot 6, step 6.1a): a mock exam, whose correction may be published to the
 * candidates, or an exam - a situation of CCF -, whose gaps are never shown to them.
 */
enum ExamKind: string implements HasBadge
{
    case Mock = 'mock';
    case Exam = 'exam';

    public function label(): string
    {
        return match ($this) {
            self::Mock => 'Épreuve blanche',
            self::Exam => 'Épreuve',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Mock => BadgeTone::Neutral,
            self::Exam => BadgeTone::Info,
        };
    }
}
