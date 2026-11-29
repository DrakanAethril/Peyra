<?php

declare(strict_types=1);

namespace App\Service\Shared\Changelog;

/** What a line of a release note is about, as written in config/changelog.yaml. */
enum ReleaseEntryType: string
{
    case New = 'nouveaute';
    case Change = 'modification';
    case Fix = 'fix';
    case Internal = 'interne';
    case Other = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Nouveauté',
            self::Change => 'Modification',
            self::Fix => 'Correction',
            self::Internal => 'Interne',
            self::Other => 'Autre',
        };
    }
}
