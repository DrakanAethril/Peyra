<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierShare;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Security\Voter\DossierRightVoter;
use App\Tests\Support\SavesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * What the teacher sets of a collective agreement (step 9A.12; conception § 16.5), setting by setting, with the right
 * its screen asks: the agreement (Établissement), the company seniority bonus kept (rubrique 1010, Rubriques), the
 * provident and health contracts (Organismes) and the split (the rubrique's rates) under PAYROLL_SETTINGS; the level and
 * the trial period of each employee (the fiche) under PAYROLL_ENTER. In a template: its author, a colleague it is shared
 * with « en modification » and, for the common library, an administrator; a colleague who reads it only, another teacher
 * and a student, none. In a student's copy: its holder - the assistance level then decides what the fiche lets through.
 */
final class AgreementSettingsRightsTest extends KernelTestCase
{
    use SavesDossiers;

    private const array SETTINGS = [
        'convention' => DossierRightVoter::PAYROLL_SETTINGS,
        'prime d’ancienneté d’entreprise (1010)' => DossierRightVoter::PAYROLL_SETTINGS,
        'contrats de prévoyance et de santé' => DossierRightVoter::PAYROLL_SETTINGS,
        'répartition' => DossierRightVoter::PAYROLL_SETTINGS,
        'niveau' => DossierRightVoter::PAYROLL_ENTER,
        'période d’essai' => DossierRightVoter::PAYROLL_ENTER,
    ];

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testATemplateIsSetByItsAuthorAndTheColleaguesWhoEditIt(): void
    {
        $author = $this->account(AccountKind::Teacher, 'auteur.ccn');
        $reader = $this->account(AccountKind::Teacher, 'lecteur.ccn');
        $editor = $this->account(AccountKind::Teacher, 'redacteur.ccn');
        $other = $this->account(AccountKind::Teacher, 'autre.ccn');
        $student = $this->account(AccountKind::Student, 'etu.ccn');
        $template = $this->savedDossier(DossierKind::Template, $author);
        $this->entityManager->persist(new DossierShare($template, $reader, false, new \DateTimeImmutable('2026-11-28')));
        $this->entityManager->persist(new DossierShare($template, $editor, true, new \DateTimeImmutable('2026-11-28')));
        $this->entityManager->flush();

        foreach (self::SETTINGS as $setting => $attribute) {
            self::assertTrue($this->grants($author, $template, $attribute), $setting.' : l’auteur');
            self::assertTrue($this->grants($editor, $template, $attribute), $setting.' : partagé en modification');
            self::assertFalse($this->grants($reader, $template, $attribute), $setting.' : partagé en lecture');
            self::assertFalse($this->grants($other, $template, $attribute), $setting.' : un autre enseignant');
            self::assertFalse($this->grants($student, $template, $attribute), $setting.' : un étudiant');
        }
        self::assertTrue($this->grants($reader, $template, DossierRightVoter::PAYROLL_READ), 'partagé en lecture, il lit la paie');
    }

    public function testTheCommonLibraryIsSetByAnAdministrator(): void
    {
        $teacher = $this->account(AccountKind::Teacher, 'prof.ccn');
        $administrator = $this->account(AccountKind::Teacher, 'admin.ccn');
        $administrator->makeAdministrator(new \DateTimeImmutable('2026-01-01'), null);
        $this->entityManager->flush();
        $common = $this->savedDossier(DossierKind::Template, null);

        foreach (self::SETTINGS as $setting => $attribute) {
            self::assertTrue($this->grants($administrator, $common, $attribute), $setting);
            self::assertFalse($this->grants($teacher, $common, $attribute), $setting);
        }
    }

    public function testAStudentsCopyIsSetByItsHolder(): void
    {
        $holder = $this->account(AccountKind::Student, 'titulaire.ccn');
        $other = $this->account(AccountKind::Student, 'voisin.ccn');
        $copy = $this->savedDossier(DossierKind::Student, $holder);

        foreach (self::SETTINGS as $setting => $attribute) {
            self::assertTrue($this->grants($holder, $copy, $attribute), $setting);
            self::assertFalse($this->grants($other, $copy, $attribute), $setting);
        }
    }

    private function grants(User $user, Dossier $dossier, string $attribute): bool
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return VoterInterface::ACCESS_GRANTED === self::getContainer()->get(DossierRightVoter::class)->vote($token, $dossier, [$attribute]);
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
