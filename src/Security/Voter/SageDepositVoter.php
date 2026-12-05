<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Service\Dossier\DossierHolders;
use App\Service\Mission\Sage\SageDepositTarget;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who deposits a Sage export, and who rules a mission's deposits (lot 8, step 8.3; conception § 15):
 *
 * - DEPOSIT, on a copy of the distribution a mission played on Sage is given to: its student or a
 *   member of its group, as often as they like until the mission is due back, then once if nothing
 *   was deposited; the teacher who distributed it, until the correction is published;
 * - REIMPORT and DECIDE (a correspondence imposed), on a mission played on Sage: its author.
 *
 * Nobody else, administrators included. A refusal is a 404. The deadline is real time, like a
 * hand-in's.
 *
 * @extends Voter<string, SageDepositTarget|Mission>
 */
final class SageDepositVoter extends Voter
{
    public const string DEPOSIT = 'SAGE_DEPOSIT';
    public const string REIMPORT = 'SAGE_REIMPORT';
    public const string DECIDE = 'SAGE_DECIDE';

    public function __construct(
        private readonly DossierHolders $holders,
        private readonly DistributionCopyRepository $copies,
        private readonly SageDepositRepository $deposits,
        private readonly ClockInterface $clock,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::DEPOSIT === $attribute && $subject instanceof SageDepositTarget)
            || (\in_array($attribute, [self::REIMPORT, self::DECIDE], true) && $subject instanceof Mission);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        if ($subject instanceof Mission) {
            return $subject->isOnSage() && $user->isTeacher() && $subject->getAuthor() === $user;
        }

        $assignment = $subject->assignment;
        if (!$assignment->getMission()->isOnSage() || !$this->copies->findOneBy(['distribution' => $assignment->getDistribution(), 'dossier' => $subject->copy]) instanceof DistributionCopy) {
            return false;
        }
        if ($user->isStudent()) {
            if (!\in_array($user, $this->holders->of($subject->copy), true)) {
                return false;
            }

            return $this->clock->now() <= $assignment->getDueAt() || [] === $this->deposits->findForCopy($assignment, $subject->copy);
        }

        return $user->isTeacher() && $assignment->getDistribution()->getAuthor() === $user && !$assignment->isCorrectionPublished();
    }
}
