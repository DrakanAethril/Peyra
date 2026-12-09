<?php

declare(strict_types=1);

namespace App\Service\Connector\OAuth;

/**
 * The scopes the connector understands.
 *
 * One real scope, `dossiers`: everything the connector's tools do - read the catalogue and the
 * teacher's own dossiers, build a dossier (conception § 17.7). `offline_access` is announced because
 * claude.ai asks for it when it is listed, and it is what the refresh token already is - every
 * grant gets one, so the scope changes nothing but the answer to the question.
 */
final class ConnectorScope
{
    public const string DOSSIERS = 'dossiers';

    public const string OFFLINE_ACCESS = 'offline_access';

    /** @var list<string> */
    public const array SUPPORTED = [self::DOSSIERS, self::OFFLINE_ACCESS];

    /**
     * The scope a grant is recorded with, from what the client asked for - or null when it asked for
     * something this server does not know. An empty request means the default scope.
     */
    public static function normalize(string $requested): ?string
    {
        $scopes = array_values(array_unique(array_filter(preg_split('/\s+/', trim($requested)) ?: [], static fn (string $scope): bool => '' !== $scope)));

        if ([] === $scopes) {
            return self::DOSSIERS;
        }

        if ([] !== array_diff($scopes, self::SUPPORTED)) {
            return null;
        }

        if (!\in_array(self::DOSSIERS, $scopes, true)) {
            array_unshift($scopes, self::DOSSIERS);
        }

        return implode(' ', $scopes);
    }
}
