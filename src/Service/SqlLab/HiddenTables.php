<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * The tables a viewer chose to hide in the Requêteur SQL (the schema beside the editor and the
 * diagram under it): a comfort of this computer, kept in a cookie the page writes for the dossier's
 * own path (`/d/{dossier}/sql`), so that the server draws the page already without them. Only the
 * names of the teaching schema are read; anything else in the cookie is ignored. Hiding a table
 * hides nothing from a query: the base keeps every table.
 */
final class HiddenTables
{
    public const string COOKIE = 'px_sql_hidden';
    public const string SEPARATOR = '.';

    /** @return list<string> the hidden tables, in the schema's order */
    public static function fromCookie(?string $value): array
    {
        $named = array_flip(explode(self::SEPARATOR, (string) $value));

        return array_values(array_filter(TeachingSchema::tableNames(), static fn (string $name): bool => isset($named[$name])));
    }

    /**
     * @param list<string> $hidden
     *
     * @return list<SchemaTable> the tables still shown
     */
    public static function shown(array $hidden): array
    {
        return array_values(array_filter(TeachingSchema::tables(), static fn (SchemaTable $table): bool => !\in_array($table->name, $hidden, true)));
    }
}
