<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Security\Voter\ImpersonationVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * An administrator enters any teacher's or student's account but an administrator's; a teacher a
 * student of their classes this year; a student nobody's; and never from an account already entered.
 */
final class ImpersonationVoterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ImpersonationVoter $voter;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->voter = self::getContainer()->get(ImpersonationVoter::class);
    }

    public function testATeacherEntersTheStudentsOfTheirClassesThisYearOnly(): void
    {
        [$current, $past, $other] = $this->classes();
        $teacher = $this->account(AccountKind::Teacher, 'teacher');
        $mine = $this->student('mine', $current);
        $last = $this->student('last', $past);
        $elsewhere = $this->student('elsewhere', $other);
        foreach ([$current, $past] as $class) {
            $this->entityManager->persist(new TeacherClass($teacher, $class, new \DateTimeImmutable('2026-11-29'), null));
        }
        $this->entityManager->flush();

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($teacher, $mine));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($teacher, $last), 'last year’s class only');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($teacher, $elsewhere));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($teacher, $this->account(AccountKind::Teacher, 'colleague')));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($teacher, $teacher));
    }

    public function testAnAdministratorEntersEveryoneButAnAdministrator(): void
    {
        [$current] = $this->classes();
        $admin = $this->account(AccountKind::Teacher, 'admin');
        $admin->makeAdministrator(new \DateTimeImmutable('2026-11-29'), null);
        $other = $this->account(AccountKind::Teacher, 'other-admin');
        $other->makeAdministrator(new \DateTimeImmutable('2026-11-29'), null);
        $this->entityManager->flush();

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($admin, $this->account(AccountKind::Teacher, 'colleague')));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($admin, $this->student('anyone', $current)));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($admin, $other));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($admin, $admin));
    }

    public function testAStudentAndAnAccountAlreadyEnteredEnterNobody(): void
    {
        [$current] = $this->classes();
        $student = $this->student('student', $current);
        $admin = $this->account(AccountKind::Teacher, 'admin');
        $admin->makeAdministrator(new \DateTimeImmutable('2026-11-29'), null);
        $teacher = $this->account(AccountKind::Teacher, 'teacher');
        $this->entityManager->flush();

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($student, $this->student('classmate', $current)));
        $entered = new SwitchUserToken($teacher, 'main', $teacher->getRoles(), new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter->vote($entered, $student, [ImpersonationVoter::SWITCH]));
    }

    public function testOtherSubjectsAndAttributesAbstain(): void
    {
        $teacher = $this->account(AccountKind::Teacher, 'teacher');

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote(new UsernamePasswordToken($teacher, 'main', $teacher->getRoles()), $teacher, ['ROLE_ALLOWED_TO_SWITCH']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote(new UsernamePasswordToken($teacher, 'main', $teacher->getRoles()), 'login', [ImpersonationVoter::SWITCH]));
    }

    /** @return array{SchoolClass, SchoolClass, SchoolClass} a class of the current year, one of last year, another of the current year */
    private function classes(): array
    {
        $at = new \DateTimeImmutable('2026-11-29');
        $past = new SchoolYear(new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable('2026-08-31'), $at);
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $classes = [new SchoolClass($year, 'BTS CG 1', ClassLevel::First, $at), new SchoolClass($past, 'BTS CG 1', ClassLevel::First, $at), new SchoolClass($year, 'BTS CG 2', ClassLevel::Second, $at)];
        foreach ([$past, $year, ...$classes] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $classes;
    }

    private function student(string $login, SchoolClass $class): User
    {
        $student = $this->account(AccountKind::Student, $login);
        $this->entityManager->persist(new Enrolment($student, $class, EnrolmentOrigin::Manual, new \DateTimeImmutable('2026-11-29'), null));
        $this->entityManager->flush();

        return $student;
    }

    private function account(AccountKind $kind, string $login): User
    {
        $user = new User('uidNumber:'.$login, $login, ucfirst($login), $kind, AccountKind::Teacher === $kind ? EntryBasis::TeacherGroup : EntryBasis::StudentGroup, [], new \DateTimeImmutable('2026-11-29'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function vote(User $user, User $target): int
    {
        return $this->voter->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), $target, [ImpersonationVoter::SWITCH]);
    }
}
