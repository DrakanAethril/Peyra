<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

use App\Enum\Dossier\BuildChunkKind;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\Chunk\PayrollChunk;
use App\Service\Dossier\Build\Format\Chunk\ScenarioChunk;

/**
 * One chunk of `peyra-dossier/1` read whole (BuildDocumentReader): its nature, its version, the model's `notes`, the
 * converted record and the typed chunk built from it.
 */
final readonly class BuildDocument
{
    public function __construct(
        public BuildChunkKind $kind,
        public int $version,
        public ?string $notes,
        public BuildRecord $record,
        public CompanyChunk|OpeningChunk|ScenarioChunk|OperationsChunk|PayrollChunk|MissionsChunk $chunk,
    ) {
    }
}
