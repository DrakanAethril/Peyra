<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Service\Document\Generator\InvoiceOrder;
use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * One mission of `peyra-dossier/1` once read (conception § 17.3.5): its sheet, its pièces as the generator's form takes
 * them (DemoDocumentFile::orderOf(), with the errors slipped into each), and the gestures of its setup and its answer.
 */
final readonly class BuildMission
{
    /**
     * @param list<InvoiceOrder>      $pieces
     * @param list<list<BuildRecord>> $errors one list per pièce, in the pièces' order
     * @param list<BuildGesture>      $setup
     * @param list<BuildGesture>      $answer
     */
    public function __construct(
        public BuildRecord $sheet,
        public array $pieces,
        public array $errors,
        public array $setup,
        public array $answer,
    ) {
    }
}
