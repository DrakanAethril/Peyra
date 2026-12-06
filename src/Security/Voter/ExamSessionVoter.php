<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * An exam session is its author's (lot 6, step 6.1a; QUESTIONS 2026-12-06): they prepare it, change it,
 * conduct it, read its journal and its hand-ins. Nobody else - neither another teacher of the class nor
 * an administrator. A student reaches only their own exam screens, through their dossier.
 *
 * @extends Voter<string, ExamSession>
 */
final class ExamSessionVoter extends Voter
{
    public const string MANAGE = 'EXAM_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE === $attribute && $subject instanceof ExamSession;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && $user->isTeacher() && $subject->getAuthor() === $user;
    }
}
