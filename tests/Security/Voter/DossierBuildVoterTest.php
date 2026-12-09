<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Security\Voter\DossierBuildVoter;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/** A construction « Avec Claude » is its author's alone (step 10.6a): a colleague, an administrator, a student get nothing. */
final class DossierBuildVoterTest extends KernelTestCase
{
    use SavesDossiers;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testOnlyItsAuthor(): void
    {
        $author = $this->account(AccountKind::Teacher, 'auteur');
        $colleague = $this->account(AccountKind::Teacher, 'collegue');
        $administrator = $this->account(AccountKind::Teacher, 'admin');
        $administrator->makeAdministrator(new \DateTimeImmutable('2026-01-01'), null);
        $student = $this->account(AccountKind::Student, 'manon');
        $build = new DossierBuild($author, $this->savedDossier(DossierKind::Template, $author), 1, new \DateTimeImmutable('2026-12-09'));
        $this->entityManager->persist($build);
        $this->entityManager->flush();

        self::assertSame([true, true], $this->votes($author, $build));
        self::assertSame([false, false], $this->votes($colleague, $build));
        self::assertSame([false, false], $this->votes($administrator, $build), 'Une construction n’est qu’à son auteur, administrateurs compris.');
        self::assertSame([false, false], $this->votes($student, $build));
    }

    /** @return list<bool> */
    private function votes(User $user, DossierBuild $build): array
    {
        $voter = self::getContainer()->get(DossierBuildVoter::class);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return array_map(static fn (string $attribute): bool => VoterInterface::ACCESS_GRANTED === $voter->vote($token, $build, [$attribute]), [DossierBuildVoter::VIEW, DossierBuildVoter::CHANGE]);
    }

    private function account(AccountKind $kind, string $login): User
    {
        $student = AccountKind::Student === $kind;
        $user = new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
