<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * A chunk `scenario` once read: the story, the monthly targets, the events, the ratios the scenario commits to, the
 * days things are paid and the state the last month leaves. Nothing of it is installed as such: the assembly reads its
 * `settings` and `end_state`, the plausibility report its targets.
 */
final readonly class ScenarioChunk
{
    public function __construct(public BuildRecord $scenario)
    {
    }

    /** @return list<BuildRecord> */
    public function targets(): array
    {
        return $this->scenario->records('targets');
    }

    public function settings(): BuildRecord
    {
        return $this->scenario->record('settings');
    }

    public function endState(): ?BuildRecord
    {
        return $this->scenario->optionalRecord('end_state');
    }
}
