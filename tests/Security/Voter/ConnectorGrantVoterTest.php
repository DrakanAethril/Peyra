<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Security\Voter\ConnectorGrantVoter;
use App\Tests\Support\IdentityFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/** A connection to Claude is revoked from « Connexions à Claude » by its teacher alone (step 10.11). */
final class ConnectorGrantVoterTest extends TestCase
{
    public function testOnlyItsTeacherRevokesAConnection(): void
    {
        $owner = IdentityFixtures::teacher(1, 'Sophie Durand');
        $colleague = IdentityFixtures::teacher(2, 'Marc Leroy');
        $administrator = IdentityFixtures::teacher(3, 'Jean-Pierre Martin');
        $administrator->makeAdministrator(new \DateTimeImmutable('2026-01-01'), null);
        $student = IdentityFixtures::student(4, 'Inès Morel');
        $at = new \DateTimeImmutable('2026-12-09');
        $grant = new OAuthGrant($owner, new OAuthClient('c', 'Claude', ['https://claude.ai/api/mcp/auth_callback'], null, $at), 'dossiers', $at);

        self::assertTrue($this->revokes($owner, $grant));
        self::assertFalse($this->revokes($colleague, $grant));
        self::assertFalse($this->revokes($administrator, $grant), 'L’administration révoque depuis son propre écran.');
        self::assertFalse($this->revokes($student, $grant));
    }

    private function revokes(User $user, OAuthGrant $grant): bool
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return VoterInterface::ACCESS_GRANTED === new ConnectorGrantVoter()->vote($token, $grant, [ConnectorGrantVoter::REVOKE]);
    }
}
