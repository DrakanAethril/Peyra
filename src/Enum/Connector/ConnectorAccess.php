<?php

declare(strict_types=1);

namespace App\Enum\Connector;

/**
 * Who may use the Claude connector (conception § 17.7.1): Peyra has no catalogue of features, so
 * one setting of Paramètres › Administration › Connecteur Claude decides. Delivered « administrators
 * only »: an administrator tries it first.
 */
enum ConnectorAccess: string
{
    case Closed = 'closed';
    case Administrators = 'administrators';
    case Teachers = 'teachers';

    public const self DEFAULT = self::Administrators;

    public function label(): string
    {
        return match ($this) {
            self::Closed => 'Fermé',
            self::Administrators => 'Administrateurs seulement',
            self::Teachers => 'Tous les enseignants',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Closed => 'Personne ne peut autoriser Claude ; les connexions en place ne servent plus.',
            self::Administrators => 'Les administrateurs de Peyra seulement, pour essayer le connecteur.',
            self::Teachers => 'Chaque enseignant de la filière, avec son propre mot de passe du connecteur.',
        };
    }

    /** Whether a teacher, administrator or not, may use the connector under this setting. */
    public function opensTo(bool $teacher, bool $administrator): bool
    {
        return $teacher && match ($this) {
            self::Closed => false,
            self::Administrators => $administrator,
            self::Teachers => true,
        };
    }
}
