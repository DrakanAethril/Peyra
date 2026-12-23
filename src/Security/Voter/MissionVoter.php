<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * A mission of the library is its author's (step 2.9a): they open it, change it, duplicate it and
 * give it. Nobody else reads it - a colleague, an administrator, a student -: what it holds is the
 * answer to what the students will do. A refusal is a 404.
 *
 * A mission of the common library, delivered with Peyra (step 12.4), has no author: every teacher reads it with its
 * answer key, gives it to their own distributions and duplicates it, and **nobody changes it** - a change is made on
 * one's own copy. An administrator takes it away (DELETE), and it does not come back.
 *
 * @extends Voter<string, Mission>
 */
final class MissionVoter extends Voter
{
    public const string VIEW = 'MISSION_VIEW';
    public const string GIVE = 'MISSION_GIVE';
    public const string DUPLICATE = 'MISSION_DUPLICATE';
    public const string EDIT = 'MISSION_EDIT';
    public const string DELETE = 'MISSION_DELETE';

    private const array ALL = [self::VIEW, self::GIVE, self::DUPLICATE, self::EDIT, self::DELETE];

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, self::ALL, true) && $subject instanceof Mission;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || !$user->isTeacher()) {
            return false;
        }

        return match ($attribute) {
            self::DELETE => $subject->isCommon() && $user->isAdministrator(),
            self::EDIT => $subject->getAuthor() === $user,
            default => $subject->isCommon() || $subject->getAuthor() === $user,
        };
    }
}
