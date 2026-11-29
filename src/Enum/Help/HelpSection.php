<?php

declare(strict_types=1);

namespace App\Enum\Help;

/**
 * The three sections of the teachers' help (lot 7, step 7.1), in the order of the contents page.
 * An article names its section by the value, in its header (`section: prise-en-main`).
 */
enum HelpSection: string
{
    case GettingStarted = 'prise-en-main';
    case FirstResources = 'premieres-ressources';
    case Classroom = 'conduire-la-classe';

    public function label(): string
    {
        return match ($this) {
            self::GettingStarted => 'Prise en main',
            self::FirstResources => 'Créer ses premières ressources',
            self::Classroom => 'Conduire la classe',
        };
    }
}
