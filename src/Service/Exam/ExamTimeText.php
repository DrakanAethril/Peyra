<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Service\Shared\FrenchFormat;

/**
 * An exam's time in words (lot 6, step 6.1b), the server's half of what `exam_clock_controller.js` says
 * as it counts: the minutes left rounded up (« 1 h 42 », « 7 min », « moins d’une minute »), and the time
 * a candidate is granted (« 2 h, plus 40 min de temps majoré »).
 */
final class ExamTimeText
{
    public static function remaining(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0'."\u{00A0}".'min';
        }
        if ($seconds < 60) {
            return 'moins d’une minute';
        }

        return FrenchFormat::duration(intdiv($seconds + 59, 60));
    }

    public static function granted(int $durationMinutes, int $extraTimePercent, int $extensionMinutes = 0): string
    {
        $extra = ExamClock::grantedMinutes($durationMinutes, $extraTimePercent) - $durationMinutes;
        $text = FrenchFormat::duration($durationMinutes);
        if ($extra > 0) {
            $text .= ', plus '.FrenchFormat::duration($extra).' de temps majoré';
        }
        if ($extensionMinutes > 0) {
            $text .= ($extra > 0 ? ' et ' : ', plus ').FrenchFormat::duration($extensionMinutes).' de prolongation';
        }

        return $text;
    }
}
