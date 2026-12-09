<?php

declare(strict_types=1);

namespace App\Service\Connector\OAuth;

use App\Entity\Connector\OAuthToken;
use App\Enum\Connector\OAuthTokenKind;
use App\Repository\Connector\OAuthTokenRepository;

/**
 * « Does this bearer open the connector, and for whom? » - the question the MCP firewall will ask
 * (step 10.12).
 *
 * Refuses, without saying which: an unknown or malformed secret, a refresh token presented as an
 * access token, an expired token, and a token whose grant was revoked.
 */
final readonly class AccessTokenVerifier
{
    public function __construct(private OAuthTokenRepository $tokens)
    {
    }

    public function verify(string $bearer, \DateTimeImmutable $now): ?OAuthToken
    {
        $parts = OAuthSecret::split($bearer, OAuthTokenKind::Access->prefix());
        $token = null === $parts ? null : $this->tokens->findOneBySelector($parts['selector']);

        if (null === $parts || null === $token
            || OAuthTokenKind::Access !== $token->getKind()
            || !OAuthSecret::verifies($parts['verifier'], $token->getVerifierHash())
            || $token->isExpiredAt($now)
            || $token->getGrant()->isRevoked()) {
            return null;
        }

        return $token;
    }
}
