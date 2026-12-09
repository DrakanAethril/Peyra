<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Plausibility\PlausibilityReport;
use App\Service\Dossier\Build\Validation\BuildPreview;

/**
 * A chunk tried without being kept (`dossier_validate`, `dossier_add` in `dryRun`, conception § 17.7.4): read and
 * accepted, what Peyra would compute from it, and the plausibility report the construction would have with it.
 */
final readonly class BuildTrial
{
    public function __construct(
        public BuildDocument $document,
        public BuildPreview $preview,
        public PlausibilityReport $report,
    ) {
    }
}
