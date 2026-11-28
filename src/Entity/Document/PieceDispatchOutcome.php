<?php

declare(strict_types=1);

namespace App\Entity\Document;

/** What became of one dossier of a PieceDispatch. */
enum PieceDispatchOutcome
{
    case Delivered;
    case Skipped;
    case Failed;
}
