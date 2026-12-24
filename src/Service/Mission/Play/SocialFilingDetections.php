<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Payroll\SocialFilingNature;
use App\Repository\Payroll\SocialFilingRepository;
use App\Service\Payroll\Filing\SocialFilingHead;
use App\Service\Payroll\Filing\SocialFilingHeads;

/**
 * The tasks a mission's dossier ticks by its filings on the simulated social portal (lot 13, § 7, step 13.5), for one
 * dossier or a class's at once, in one query (MissionDetections, inside a context across them). `isDone()` is the rule,
 * pure: a student had a filing accepted, and none of the rejections is left without a new one - an event rejected for the
 * wrong employee is answered by the one accepted for another, or the task would ask for a false report. It says « fait », never
 * « juste » (design-ux.md A11): neither the month, the employee nor the days are judged - the correction does.
 *
 * A copy carries its template's filings with whoever filed them, a teacher or nobody: those of the starting point do not
 * do the work of the mission.
 */
final readonly class SocialFilingDetections
{
    public function __construct(private SocialFilingRepository $filings)
    {
    }

    /**
     * @param list<Dossier> $dossiers
     *
     * @return array<int, array<string, bool>> by dossier id, then by MissionTaskCheck value; a dossier without any filing absent
     */
    public function of(array $dossiers): array
    {
        return array_map(static fn (SocialFilingHeads $filings): array => [
            MissionTaskCheck::DsnFiled->value => self::isDone($filings, false),
            MissionTaskCheck::EventReported->value => self::isDone($filings, true),
        ], $this->filings->findHeads($dossiers));
    }

    public static function isDone(SocialFilingHeads $filings, bool $events): bool
    {
        $ofKind = static fn (SocialFilingHead $filing): bool => $events === (SocialFilingNature::Monthly !== $filing->nature);

        return [] === array_filter($filings->leftRejected(), static fn (SocialFilingHead $filing): bool => $ofKind($filing) && !$filings->isTakenUp($filing))
            && [] !== array_filter($filings->filings, static fn (SocialFilingHead $filing): bool => $ofKind($filing) && $filing->accepted && $filing->filedByStudent);
    }
}
