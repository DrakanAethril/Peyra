<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Identity\User;
use App\Service\Dossier\DossierHolders;
use App\Service\Exam\ExamLocks;
use App\Service\Identity\ImpersonationRule;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * « Se connecter en tant que »: the firewall's `switch_user` asks this attribute about the account
 * asked for (config/packages/security.yaml), which is the door - the screen that offers the
 * accounts (ImpersonationController) is only the picker. The rule is ImpersonationRule. One hop
 * only: an account entered already answers no.
 *
 * @extends Voter<string, User>
 */
final class ImpersonationVoter extends Voter
{
    public const string SWITCH = 'CAN_SWITCH_USER';

    public function __construct(private readonly DossierHolders $holders, private readonly ExamLocks $exams, private readonly ClockInterface $clock)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::SWITCH === $attribute && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if ($token instanceof SwitchUserToken || !$actor instanceof User || !$actor->isTeacher()) {
            return false;
        }
        $sameAccount = $actor->getId() === $subject->getId();

        return ImpersonationRule::allows(
            $actor->isTeacher(),
            $actor->isAdministrator(),
            $sameAccount,
            $subject->isTeacher(),
            $subject->isAdministrator(),
            !$actor->isAdministrator() && !$sameAccount && $subject->isStudent() && $this->holders->teachesThisYear($actor, [$subject]),
            $subject->isStudent() && null !== $this->exams->underWayFor($subject, $this->clock->now()),
        );
    }
}
