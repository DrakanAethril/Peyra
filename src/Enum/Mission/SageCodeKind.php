<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * The three kinds of code a Sage export names and a deposit matches to the dossier's (lot 8,
 * conception § 15): an account (CompteNum), a third party (CompAuxNum), a journal (JournalCode).
 */
enum SageCodeKind: string
{
    case Account = 'account';
    case ThirdParty = 'third_party';
    case Journal = 'journal';

    public function label(): string
    {
        return match ($this) {
            self::Account => 'Compte',
            self::ThirdParty => 'Tiers',
            self::Journal => 'Journal',
        };
    }
}
