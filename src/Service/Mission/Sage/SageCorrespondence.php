<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;
use App\Service\Accounting\Fec\Import\FecImportAccount;
use App\Service\Accounting\Fec\Import\FecImportJournal;
use App\Service\Accounting\Fec\Import\FecImportThirdParty;

/**
 * What a code of a Sage export stands for in the dossier (SageCorrespondenceRules): the code
 * found or decided, the one the deposit creates and how to create it, or none - and then why.
 */
final readonly class SageCorrespondence
{
    public function __construct(
        public SageCodeKind $kind,
        /** The code of Sage (SageCorrespondenceRules::key()). */
        public string $code,
        /** Its label in the file (CompteLib, CompAuxLib, JournalLib). */
        public string $label,
        public SageMatch $match,
        /** The dossier's code it stands for, existing or created by the deposit; null when none. */
        public ?string $target,
        /** What the deposit creates, when the match is « créé dans le dépôt ». */
        public FecImportAccount|FecImportThirdParty|FecImportJournal|null $creation = null,
        /** Why Peyra cannot hold the code, when there is no correspondence. */
        public ?string $reason = null,
    ) {
    }
}
