<?php

declare(strict_types=1);

namespace App\Service\Identity;

/**
 * Who may « Se connecter en tant que » whom, a pure function on primitives (the user's decision of
 * 2026-11-29). An administrator enters any teacher's or student's account; a teacher enters the
 * account of a student of one of their classes this school year, the fictitious students of a test
 * class included. Nobody enters an administrator's account, nor their own, and a student enters
 * nobody's. Once inside, one acts as the other person in everything: the banner says so and the
 * administration journal keeps every entry and exit. Nobody enters the account of a student whose exam
 * time runs (lot 6, step 6.1c): only the candidate works in their exam dossier.
 */
final class ImpersonationRule
{
    public static function allows(
        bool $actorIsTeacher,
        bool $actorIsAdministrator,
        bool $sameAccount,
        bool $targetIsTeacher,
        bool $targetIsAdministrator,
        bool $actorTeachesTarget,
        bool $targetSitsAnExam = false,
    ): bool {
        if (!$actorIsTeacher || $sameAccount || $targetIsAdministrator || $targetSitsAnExam) {
            return false;
        }
        if ($actorIsAdministrator) {
            return true;
        }

        return !$targetIsTeacher && $actorTeachesTarget;
    }
}
