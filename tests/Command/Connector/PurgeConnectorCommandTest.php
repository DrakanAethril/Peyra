<?php

declare(strict_types=1);

namespace App\Tests\Command\Connector;

use App\Entity\Connector\OAuthAuthorizationCode;
use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Connector\OAuthToken;
use App\Entity\Identity\User;
use App\Enum\Connector\OAuthTokenKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Connector\OAuthAuthorizationCodeRepository;
use App\Repository\Connector\OAuthClientRepository;
use App\Repository\Connector\OAuthGrantRepository;
use App\Repository\Connector\OAuthTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What app:connector:purge removes (recopied from Formatool's ClaudeConnectorRetentionTest): expired
 * secrets past a month, and the clients registered by nobody's consent - never a client somebody
 * connected, nor a connection, whose number is the trace of who acted through it.
 */
final class PurgeConnectorCommandTest extends KernelTestCase
{
    public function testExpiredSecretsAndUnconsentedClientsGoConsentedClientsAndConnectionsStay(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $old = new \DateTimeImmutable('-3 months');
        $teacher = new User('uid:durand', 'durand', 'Sophie Durand', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $old);
        $probe = new OAuthClient('client-probe', 'Sonde', ['https://claude.ai/api/mcp/auth_callback'], null, $old);
        $recent = new OAuthClient('client-recent', 'Sonde récente', ['https://claude.ai/api/mcp/auth_callback'], null, new \DateTimeImmutable('-1 day'));
        $consented = new OAuthClient('client-used', 'Claude', ['https://claude.ai/api/mcp/auth_callback'], null, $old);
        $grant = new OAuthGrant($teacher, $consented, 'dossiers', $old);
        $grant->revoke($old->modify('+1 day'));
        $code = new OAuthAuthorizationCode($grant, 'cccccccccccccccc', str_repeat('0', 64), 'https://claude.ai/api/mcp/auth_callback', str_repeat('a', 43), null, $old->modify('+1 minute'));
        $expired = new OAuthToken($grant, OAuthTokenKind::Access, 'aaaaaaaaaaaaaaaa', str_repeat('0', 64), $old, $old->modify('+1 hour'));
        $live = new OAuthToken($grant, OAuthTokenKind::Refresh, 'bbbbbbbbbbbbbbbb', str_repeat('0', 64), $old, new \DateTimeImmutable('+1 month'));
        foreach ([$teacher, $probe, $recent, $consented, $grant, $code, $expired, $live] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException())->find('app:connector:purge'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 code(s), 1 jeton(s) et 1 client(s)', $tester->getDisplay());

        $entityManager->clear();
        $clients = self::getContainer()->get(OAuthClientRepository::class);
        $tokens = self::getContainer()->get(OAuthTokenRepository::class);
        self::assertNull($clients->findOneByClientId('client-probe'));
        self::assertNotNull($clients->findOneByClientId('client-recent'));
        self::assertNotNull($clients->findOneByClientId('client-used'));
        self::assertNull(self::getContainer()->get(OAuthAuthorizationCodeRepository::class)->findOneBySelector('cccccccccccccccc'));
        self::assertNull($tokens->findOneBySelector('aaaaaaaaaaaaaaaa'));
        self::assertNotNull($tokens->findOneBySelector('bbbbbbbbbbbbbbbb'));
        self::assertSame(1, self::getContainer()->get(OAuthGrantRepository::class)->count());
    }
}
