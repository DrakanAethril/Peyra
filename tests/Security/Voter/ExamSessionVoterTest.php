<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Exam\ExamKind;
use App\Enum\Identity\ClassLevel;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Exam\ExamSettings;
use App\Tests\Support\DossierFixtures;
use App\Tests\Support\IdentityFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * An exam session is its author's (lot 6, step 6.1a): another teacher of the class, an administrator and
 * a candidate answer no.
 */
final class ExamSessionVoterTest extends TestCase
{
    public function testOnlyItsAuthorManagesAnExam(): void
    {
        $at = new \DateTimeImmutable('2026-12-06 10:00');
        $author = IdentityFixtures::teacher(1, 'Prof Martin');
        $colleague = IdentityFixtures::teacher(2, 'Prof Durand');
        $administrator = IdentityFixtures::teacher(3, 'Prof Leroy');
        $administrator->makeAdministrator($at, null);
        $candidate = IdentityFixtures::student(4, 'Inès Morel');
        $class = IdentityFixtures::schoolClass(1, IdentityFixtures::year(1, 2026, true), 'BTS CG 2', ClassLevel::Second);
        $template = new Dossier(DossierKind::Template, DossierFixtures::company(), new \DateTimeImmutable('2026-03-31'), null, null, $at, null);
        $mission = new Mission($template, $author, 'Requêtes SQL', [], AssistanceLevel::Warnings, AccountingBehaviour::Propose, $at);
        $distribution = new Distribution($template, $author, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $assignment = new MissionAssignment($mission, $distribution, $author, $at, $at->modify('+4 days'));
        $settings = new ExamSettings(ExamKind::Mock, 'Requêtes SQL', 120, $at->modify('+4 days'), AssistanceLevel::None, AccountingBehaviour::LetEnter, '', []);
        $session = new ExamSession($class, $author, $mission, $settings, $distribution, $assignment, str_repeat('a', 32), $at);

        self::assertTrue($this->grants($author, $session));
        self::assertFalse($this->grants($colleague, $session), 'Un autre enseignant de la classe ne conduit pas l’épreuve.');
        self::assertFalse($this->grants($administrator, $session), 'Pas de passe-droit d’administrateur.');
        self::assertFalse($this->grants($candidate, $session));
    }

    private function grants(User $user, ExamSession $session): bool
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return VoterInterface::ACCESS_GRANTED === new ExamSessionVoter()->vote($token, $session, [ExamSessionVoter::MANAGE]);
    }
}
