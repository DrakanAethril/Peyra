<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A connection to Claude is its teacher's: they revoke it from « Connexions à Claude ». An
 * administrator revokes anybody's from Administration › Connecteur Claude, a screen the
 * `access_control` reserves to them - not through this vote.
 *
 * @extends Voter<string, OAuthGrant>
 */
final class ConnectorGrantVoter extends Voter
{
    public const string REVOKE = 'CONNECTOR_GRANT_REVOKE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::REVOKE === $attribute && $subject instanceof OAuthGrant;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && $user->isTeacher() && $subject->getUser() === $user;
    }
}
