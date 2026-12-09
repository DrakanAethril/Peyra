<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Enum\Dossier\BuildGestureKind;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Demo\DemoAnalyticsFile;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;

/**
 * One gesture of a mission's `setup` or `answer`: its kind, its data as read, and - for the payroll's gestures and the
 * cost study - the shape AnswerGestures and the demonstration already play (DemoPayrollMissionFile, DemoAnalyticsFile).
 *
 * @phpstan-import-type PayrollGesture from DemoPayrollMissionFile
 * @phpstan-import-type DemoCostStudy from DemoAnalyticsFile
 */
final readonly class BuildGesture
{
    /**
     * @param PayrollGesture|null $payroll
     * @param DemoCostStudy|null  $costStudy
     */
    public function __construct(
        public BuildGestureKind $kind,
        public BuildRecord $data,
        public ?array $payroll = null,
        public ?array $costStudy = null,
    ) {
    }
}
