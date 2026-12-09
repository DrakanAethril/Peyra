<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A construction « Avec Claude » is its author's alone (conception § 17.7.3), administrators included: VIEW reads it
 * (its chunks, its report, its check), CHANGE gives it a chunk or another gesture of DossierBuilds. Anybody else - a
 * refusal reads as a 404.
 *
 * @extends Voter<string, DossierBuild>
 */
final class DossierBuildVoter extends Voter
{
    public const string VIEW = 'DOSSIER_BUILD_VIEW';
    public const string CHANGE = 'DOSSIER_BUILD_CHANGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::VIEW, self::CHANGE], true) && $subject instanceof DossierBuild;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && $user->isTeacher() && $subject->getAuthor() === $user;
    }
}
