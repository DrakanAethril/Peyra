<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * What a gap between the answer key and a student's entries is (conception § 6, step 2.11a): an
 * entry missing or in excess, its journal or its date, and on one of its lines the account, the
 * amount, the side, the third party, a line missing or a line in excess.
 */
enum GapType: string
{
    case MissingEntry = 'missing_entry';
    case ExtraEntry = 'extra_entry';
    case Journal = 'journal';
    case Date = 'date';
    case Account = 'account';
    case Amount = 'amount';
    case Side = 'side';
    case ThirdParty = 'third_party';
    case MissingLine = 'missing_line';
    case ExtraLine = 'extra_line';

    public function label(): string
    {
        return match ($this) {
            self::MissingEntry => 'Écriture manquante',
            self::ExtraEntry => 'Écriture en trop',
            self::Journal => 'Journal',
            self::Date => 'Date',
            self::Account => 'Compte',
            self::Amount => 'Montant',
            self::Side => 'Sens',
            self::ThirdParty => 'Tiers',
            self::MissingLine => 'Ligne manquante',
            self::ExtraLine => 'Ligne en trop',
        };
    }
}
