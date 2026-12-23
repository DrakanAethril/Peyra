<?php

declare(strict_types=1);

namespace App\Enum\Help;

/**
 * The sections of the teachers' help (lot 7, steps 7.1 and 7.9; « Comptabilité et paie », step 11.1), in the order of the contents page.
 * An article names its section by the value, in its header (`section: prise-en-main`).
 */
enum HelpSection: string
{
    case GettingStarted = 'prise-en-main';
    case FirstResources = 'premieres-ressources';
    case Classroom = 'conduire-la-classe';
    case Processes = 'les-sept-processus';
    case AccountingPayroll = 'comptabilite-et-paie';
    case Administration = 'administrer';
    case Sharing = 'partager-et-ailleurs';
    case Troubleshooting = 'questions-et-depannage';

    public function label(): string
    {
        return match ($this) {
            self::GettingStarted => 'Prise en main',
            self::FirstResources => 'Créer ses premières ressources',
            self::Classroom => 'Conduire la classe',
            self::Processes => 'Les sept processus et leurs missions',
            self::AccountingPayroll => 'Comptabilité et paie',
            self::Administration => 'Administrer Peyra',
            self::Sharing => 'Partager, et travailler avec d’autres outils',
            self::Troubleshooting => 'Questions et dépannage',
        };
    }
}
