<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Plausibility\DossierPlausibility;
use App\Service\Dossier\Build\Plausibility\PlausibilityFacts;
use App\Service\Dossier\Build\Plausibility\PlausibilityReport;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\Build\Validation\BuildReferencesReader;
use App\Service\Dossier\Build\Validation\BuildValidator;

/**
 * What a construction installed, read again from the documents it keeps: each installed chunk replayed through the
 * validator against those before it, in rank order - the pairs (chunk, preview) the plausibility report reads
 * (DossierPlausibility, step 10.5), and the snapshot the next chunk is validated against. A chunk that no longer passes
 * (a reference changed since) is a fault of Peyra, never silently dropped.
 */
final readonly class DossierBuildHistory
{
    public function __construct(
        private DossierBuildChunkRepository $chunks,
        private BuildReferencesReader $references,
        private BuildValidator $validator,
    ) {
    }

    /** The references with the construction's installed chunks accepted, and its count of chunks received. */
    public function references(DossierBuild $build): BuildReferences
    {
        $documents = array_map(static fn (array $pair): BuildDocument => $pair[0], $this->pairs($build));

        return $this->references->read()->withConstruction($documents, $this->chunks->countReceived($build));
    }

    /** @return list<array{0: BuildDocument, 1: BuildPreview}> its installed chunks and their previews, by rank */
    public function pairs(DossierBuild $build): array
    {
        $base = $this->references->read();
        $pairs = [];
        $accepted = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            $validation = $this->validator->validate($chunk->getJson(), $base->withConstruction($accepted, \count($accepted)));
            if (!$validation->isAccepted() || null === $validation->document || null === $validation->preview) {
                throw new \LogicException(\sprintf('The installed chunk %d of construction %d no longer passes: %s', $chunk->getRank(), (int) $build->getId(), null === $validation->refusal ? '' : $validation->refusal->message));
            }
            $accepted[] = $validation->document;
            $pairs[] = [$validation->document, $validation->preview];
        }

        return $pairs;
    }

    public function report(DossierBuild $build): PlausibilityReport
    {
        return DossierPlausibility::report(PlausibilityFacts::from($this->pairs($build)));
    }
}
