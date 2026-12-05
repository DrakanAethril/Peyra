<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * How a code of a Sage export found its correspondence in the dossier (SageCorrespondenceRules,
 * conception § 15): the teacher's decision first, then the rule in its order - or created in the
 * deposit, or none at all, when Peyra cannot hold the code.
 */
enum SageMatch: string
{
    case Decided = 'decided';
    /** The same number (padded to six digits), the same third party's code, the same journal's code. */
    case SameCode = 'same_code';
    /** The only account with the same root once its trailing zeros are dropped. */
    case SameRoot = 'same_root';
    /** The third party whose auxiliary code is the CompAuxNum. */
    case SameAuxiliary = 'same_auxiliary';
    /** The only third party of that name (case and accents aside) on the same collective. */
    case SameName = 'same_name';
    /** The only journal of the dossier of the same type (purchases, sales, à-nouveaux). */
    case SameType = 'same_type';
    /** The bank or cash journal whose counterpart is the account on every entry. */
    case SameCounterpart = 'same_counterpart';
    case Created = 'created';
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Decided => 'décidé par l’enseignant',
            self::SameCode => 'même code',
            self::SameRoot => 'même racine',
            self::SameAuxiliary => 'même code auxiliaire',
            self::SameName => 'même nom',
            self::SameType => 'seul journal du type',
            self::SameCounterpart => 'même contrepartie',
            self::Created => 'créé dans le dépôt',
            self::None => 'sans correspondance',
        };
    }
}
