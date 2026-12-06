<?php

declare(strict_types=1);

namespace App\Tests\Service\Identity;

use App\Service\Identity\ImpersonationRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** « Se connecter en tant que »: who enters whose account (the user's decision of 2026-11-29). */
final class ImpersonationRuleTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool, bool, bool, bool, bool, bool}> */
    public static function cases(): iterable
    {
        // actor teacher, actor admin, same account, target teacher, target admin, actor teaches target, target sits an exam → allowed
        yield 'an administrator enters a teacher' => [true, true, false, true, false, false, false, true];
        yield 'an administrator enters any student' => [true, true, false, false, false, false, false, true];
        yield 'an administrator never enters another administrator' => [true, true, false, true, true, false, false, false];
        yield 'nobody enters their own account' => [true, true, true, true, true, false, false, false];
        yield 'a teacher enters a student of their classes' => [true, false, false, false, false, true, false, true];
        yield 'a teacher never enters a student of another class' => [true, false, false, false, false, false, false, false];
        yield 'a teacher never enters a colleague' => [true, false, false, true, false, false, false, false];
        yield 'a teacher never enters an administrator' => [true, false, false, true, true, false, false, false];
        yield 'a teacher never enters a student whose exam time runs' => [true, false, false, false, false, true, true, false];
        yield 'nor does an administrator' => [true, true, false, false, false, false, true, false];
        yield 'a student enters nobody' => [false, false, false, false, false, true, false, false];
    }

    #[DataProvider('cases')]
    public function testTheRule(bool $actorIsTeacher, bool $actorIsAdministrator, bool $sameAccount, bool $targetIsTeacher, bool $targetIsAdministrator, bool $actorTeachesTarget, bool $targetSitsAnExam, bool $allowed): void
    {
        self::assertSame($allowed, ImpersonationRule::allows($actorIsTeacher, $actorIsAdministrator, $sameAccount, $targetIsTeacher, $targetIsAdministrator, $actorTeachesTarget, $targetSitsAnExam));
    }
}
