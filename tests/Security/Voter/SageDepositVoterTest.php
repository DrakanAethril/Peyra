<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierMember;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTool;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Security\Voter\SageDepositVoter;
use App\Service\Dossier\DossierHolders;
use App\Service\Mission\Sage\SageDepositTarget;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Who deposits a Sage export (lot 8, step 8.3; conception § 15): the student of the copy, or a
 * member of the group, as often as they like until the mission is due, then once if they deposited
 * nothing; the teacher who distributed it until the correction is published; nobody on a mission
 * played in Peyra nor for a copy of another distribution. REIMPORT and DECIDE: the mission's author.
 */
final class SageDepositVoterTest extends KernelTestCase
{
    use SavesDossiers;

    private EntityManagerInterface $entityManager;
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->at = new \DateTimeImmutable('2026-10-01 09:00');
    }

    public function testTheStudentDepositsUntilTheDeadlineThenOnceIfNothingWasDeposited(): void
    {
        [$assignment, $teacher, $manon, $lucas, $copy] = $this->given(MissionTool::Sage);
        $target = new SageDepositTarget($assignment, $copy);
        $before = $this->voter('2026-10-05 12:00');
        $after = $this->voter('2026-10-09 12:00');

        self::assertTrue($this->grants($before, $manon, $target));
        self::assertFalse($this->grants($before, $lucas, $target), 'another student of the class');
        self::assertTrue($this->grants($after, $manon, $target), 'late, a first deposit stays possible');

        $this->deposit($assignment, $copy, $manon);
        self::assertTrue($this->grants($before, $manon, $target), 'as often as they like until the deadline');
        self::assertFalse($this->grants($after, $manon, $target), 'after it, once');

        self::assertTrue($this->grants($after, $teacher, $target), 'the teacher who distributed it, whatever the deadline');
        $assignment->publishCorrection($teacher, $this->at->modify('+10 days'));
        $this->entityManager->flush();
        self::assertFalse($this->grants($after, $teacher, $target), 'until the correction is published');
    }

    public function testAMemberOfTheGroupDepositsForTheGroupsCopy(): void
    {
        [$assignment, $teacher, $manon, $lucas] = $this->given(MissionTool::Sage);
        $template = $assignment->getDistribution()->getTemplate() ?? throw new \LogicException('The template exists.');
        $group = $this->savedDossier(DossierKind::Group, null);
        $distribution = new Distribution($template, $teacher, $assignment->getDistribution()->getSchoolClass(), DistributionMode::Group, $this->at, $this->at);
        $line = DistributionCopy::forGroup($distribution, 'Groupe 2', [[$lucas, null]]);
        $line->markReady($group, $this->at);
        $given = new MissionAssignment($assignment->getMission(), $distribution, $teacher, $this->at, new \DateTimeImmutable('2026-10-08 18:00'));
        foreach ([new DossierMember($group, $lucas, $this->at), $distribution, $line, $given] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $target = new SageDepositTarget($given, $group);

        self::assertTrue($this->grants($this->voter('2026-10-05 12:00'), $lucas, $target));
        self::assertFalse($this->grants($this->voter('2026-10-05 12:00'), $manon, $target));
    }

    public function testNobodyDepositsOnAMissionPlayedInPeyraNorForACopyOfAnotherDistribution(): void
    {
        [$assignment, $teacher, $manon, , $copy] = $this->given(MissionTool::Peyra);
        $voter = $this->voter('2026-10-05 12:00');
        self::assertFalse($this->grants($voter, $manon, new SageDepositTarget($assignment, $copy)));
        self::assertFalse($this->grants($voter, $teacher, new SageDepositTarget($assignment, $copy)));

        [$sage, , $other] = $this->given(MissionTool::Sage, 'b');
        self::assertFalse($this->grants($voter, $manon, new SageDepositTarget($sage, $copy)), 'a copy of another distribution');
        self::assertFalse($this->grants($voter, $other, new SageDepositTarget($sage, $copy)));
    }

    public function testOnlyTheMissionsAuthorReimportsAndDecides(): void
    {
        [$assignment, $teacher, $manon] = $this->given(MissionTool::Sage);
        $colleague = $this->account(AccountKind::Teacher, 'prof.collegue');
        $voter = $this->voter('2026-10-05 12:00');
        $mission = $assignment->getMission();

        foreach ([SageDepositVoter::REIMPORT, SageDepositVoter::DECIDE] as $attribute) {
            self::assertTrue($this->grants($voter, $teacher, $mission, $attribute));
            self::assertFalse($this->grants($voter, $colleague, $mission, $attribute));
            self::assertFalse($this->grants($voter, $manon, $mission, $attribute));
        }
        [$peyra, $author] = $this->given(MissionTool::Peyra, 'c');
        self::assertFalse($this->grants($voter, $author, $peyra->getMission(), SageDepositVoter::REIMPORT));
    }

    /**
     * A mission given to an individual distribution, due on 08/10/2026, with Manon's copy.
     *
     * @return array{MissionAssignment, User, User, User, Dossier}
     */
    private function given(MissionTool $tool, string $suffix = 'a'): array
    {
        $teacher = $this->account(AccountKind::Teacher, 'prof.sage'.$suffix);
        $manon = $this->account(AccountKind::Student, 'manon'.$suffix);
        $lucas = $this->account(AccountKind::Student, 'lucas'.$suffix);
        $start = 2040 + 2 * (\ord($suffix) - \ord('a'));
        $year = new SchoolYear(new \DateTimeImmutable($start.'-09-01'), new \DateTimeImmutable(($start + 1).'-08-31'), $this->at);
        $class = new SchoolClass($year, 'BTS CG 1 '.$suffix, ClassLevel::First, $this->at);
        $this->entityManager->persist($year);
        $this->entityManager->persist($class);
        $template = $this->savedDossier(DossierKind::Template, $teacher);
        $copy = $this->savedDossier(DossierKind::Student, $manon, $year);
        $mission = new Mission($template, $teacher, 'Avril', [], AssistanceLevel::Warnings, AccountingBehaviour::LetEnter, $this->at);
        $mission->playOn($tool);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $this->at, $this->at);
        $line = DistributionCopy::forStudent($distribution, $manon);
        $line->markReady($copy, $this->at);
        $assignment = new MissionAssignment($mission, $distribution, $teacher, $this->at, new \DateTimeImmutable('2026-10-08 18:00'));
        foreach ([$mission, $distribution, $line, $assignment] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return [$assignment, $teacher, $manon, $lucas, $copy];
    }

    private function deposit(MissionAssignment $assignment, Dossier $copy, User $by): void
    {
        $report = ['written' => 0, 'present' => 0, 'absent' => 0, 'setAside' => [], 'created' => ['accounts' => [], 'thirdParties' => [], 'journals' => []], 'ignoredZones' => [], 'regrouped' => false, 'separator' => ';', 'encoding' => 'UTF-8'];
        $this->entityManager->persist(new SageDeposit($assignment, $copy, 'fec.txt', 'FEC', $by, $this->at, false, $report));
        $this->entityManager->flush();
    }

    private function voter(string $now): SageDepositVoter
    {
        $container = self::getContainer();

        return new SageDepositVoter($container->get(DossierHolders::class), $container->get(DistributionCopyRepository::class), $container->get(SageDepositRepository::class), new MockClock($now));
    }

    private function grants(SageDepositVoter $voter, User $user, SageDepositTarget|Mission $subject, string $attribute = SageDepositVoter::DEPOSIT): bool
    {
        return VoterInterface::ACCESS_GRANTED === $voter->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), $subject, [$attribute]);
    }

    private function account(AccountKind $kind, string $login): User
    {
        $student = AccountKind::Student === $kind;
        $user = new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], $this->at);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
