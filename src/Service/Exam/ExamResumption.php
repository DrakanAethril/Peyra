<?php

declare(strict_types=1);

namespace App\Service\Exam;

/**
 * A candidate seen again after a silence while their time ran (ExamPresence::resumption()): from when to
 * when (epoch seconds), the seconds their clock ran meanwhile, and those rounded up to the minute - what
 * « Rendre le temps perdu » offers back.
 */
final readonly class ExamResumption
{
    public function __construct(public int $from, public int $to, public int $lostSeconds, public int $minutes)
    {
    }
}
