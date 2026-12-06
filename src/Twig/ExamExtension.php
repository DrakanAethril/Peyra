<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Dossier\Dossier;
use App\Service\Exam\ExamClock;
use App\Service\Exam\ExamLock;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamTimeText;
use Symfony\Component\Clock\ClockInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * `exam_of(dossier)`: the exam candidate sitting in the dossier and their time now, null for any other
 * dossier (lot 6, step 6.1b; ExamLocks) - the shell's rule and chip, the subject in place of the mission,
 * the frozen ribbon. `exam_granted(duration, extra, extensions)`: « 2 h, plus 40 min de temps majoré ».
 * `|exam_remaining`: seconds left as the chip says them (« 1 h 42 »).
 */
final readonly class ExamExtension
{
    public function __construct(private ExamLocks $exams, private ClockInterface $clock)
    {
    }

    #[AsTwigFunction('exam_of')]
    public function of(Dossier $dossier): ?ExamLock
    {
        return $this->exams->of($dossier, $this->clock->now());
    }

    #[AsTwigFunction('exam_granted')]
    public function granted(int $durationMinutes, int $extraTimePercent, int $extensionMinutes = 0): string
    {
        return ExamTimeText::granted($durationMinutes, $extraTimePercent, $extensionMinutes);
    }

    /** The minutes granted (ExamClock): the récapitulatif's column. */
    #[AsTwigFunction('exam_granted_minutes')]
    public function grantedMinutes(int $durationMinutes, int $extraTimePercent): int
    {
        return ExamClock::grantedMinutes($durationMinutes, $extraTimePercent);
    }

    #[AsTwigFilter('exam_remaining')]
    public function remaining(int $seconds): string
    {
        return ExamTimeText::remaining($seconds);
    }
}
