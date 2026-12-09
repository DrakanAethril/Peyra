<?php

declare(strict_types=1);

namespace App\Tests\Service\Connector\OAuth;

use App\Entity\Connector\OAuthAuthorizationCode;
use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Connector\OAuthToken;
use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Connector\OAuthTokenRepository;
use App\Service\Connector\OAuth\AccessTokenVerifier;
use App\Service\Connector\OAuth\OAuthException;
use App\Service\Connector\OAuth\Pkce;
use App\Service\Connector\OAuth\TokenIssuer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The whole life of a connection's secrets (recopied from Formatool, over the test database since
 * Peyra's repositories are final): consent → code → pair → refresh → rotation, and the two replays
 * that close the connection.
 */
final class TokenIssuerTest extends KernelTestCase
{
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const string RESOURCE = 'https://peyra.example/mcp';

    private \DateTimeImmutable $now;

    private TokenIssuer $issuer;

    private AccessTokenVerifier $verifier;

    private EntityManagerInterface $entityManager;

    private OAuthClient $client;

    private OAuthGrant $grant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-09 10:00:00');
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->issuer = self::getContainer()->get(TokenIssuer::class);
        // Not used by any service before step 10.12, so not in the container yet.
        $this->verifier = new AccessTokenVerifier(self::getContainer()->get(OAuthTokenRepository::class));

        $teacher = new User('uid:durand', 'durand', 'Sophie Durand', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $this->now);
        $this->client = new OAuthClient('client-1', 'Claude', [self::REDIRECT], null, $this->now);
        $this->grant = new OAuthGrant($teacher, $this->client, 'dossiers', $this->now);
        foreach ([$teacher, $this->client, $this->grant] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    public function testACodeBuysAPairWhoseAccessTokenOpensTheConnector(): void
    {
        $pair = $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, self::VERIFIER, self::RESOURCE, $this->now);

        self::assertSame(TokenIssuer::ACCESS_TTL_SECONDS, $pair->expiresIn);
        self::assertSame('dossiers', $pair->scope);
        self::assertSame($this->grant, $this->verifier->verify($pair->accessToken, $this->now)?->getGrant());
        // A refresh token is not an access token, whatever it is presented as.
        self::assertNull($this->verifier->verify($pair->refreshToken, $this->now));
    }

    public function testNoSecretIsStoredInClear(): void
    {
        $code = $this->code();
        $pair = $this->issuer->exchangeCode($this->client, $code, self::REDIRECT, self::VERIFIER, null, $this->now);

        $connection = $this->entityManager->getConnection();
        $stored = json_encode([
            $connection->fetchAllAssociative('SELECT * FROM oauth_authorization_code'),
            $connection->fetchAllAssociative('SELECT * FROM oauth_token'),
        ]);
        self::assertIsString($stored);
        foreach ([$code, $pair->accessToken, $pair->refreshToken] as $secret) {
            self::assertStringNotContainsString(substr($secret, -64), $stored);
        }
        self::assertSame(1, $this->entityManager->getRepository(OAuthAuthorizationCode::class)->count());
        self::assertSame(2, $this->entityManager->getRepository(OAuthToken::class)->count());
    }

    public function testTheCodeMustComeBackWithItsOwnVerifierRedirectAndClient(): void
    {
        $other = new OAuthClient('client-2', 'Other', [self::REDIRECT], null, $this->now);
        $this->entityManager->persist($other);
        $this->entityManager->flush();

        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, str_repeat('b', 43), null, $this->now));
        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($this->client, $this->code(), 'http://localhost/callback', self::VERIFIER, null, $this->now));
        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($other, $this->code(), self::REDIRECT, self::VERIFIER, null, $this->now));
        $this->assertRefused('invalid_target', fn () => $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, self::VERIFIER, 'https://elsewhere.example/mcp', $this->now));
        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($this->client, 'pyac_not-a-code', self::REDIRECT, self::VERIFIER, null, $this->now));

        self::assertFalse($this->grant->isRevoked());
    }

    public function testACodeLivesOneMinute(): void
    {
        $code = $this->code();

        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($this->client, $code, self::REDIRECT, self::VERIFIER, null, $this->now->modify('+60 seconds')));
    }

    public function testACodeUsedTwiceClosesTheConnection(): void
    {
        $code = $this->code();
        $pair = $this->issuer->exchangeCode($this->client, $code, self::REDIRECT, self::VERIFIER, null, $this->now);

        $this->assertRefused('invalid_grant', fn () => $this->issuer->exchangeCode($this->client, $code, self::REDIRECT, self::VERIFIER, null, $this->now));

        self::assertTrue($this->grant->isRevoked());
        self::assertNull($this->verifier->verify($pair->accessToken, $this->now));
    }

    public function testRefreshingRotatesAndTheOldRefreshTokenCannotBeReplayed(): void
    {
        $first = $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, self::VERIFIER, null, $this->now);
        $second = $this->issuer->refresh($this->client, $first->refreshToken, $this->now);

        self::assertNotSame($first->refreshToken, $second->refreshToken);
        self::assertNotNull($this->verifier->verify($second->accessToken, $this->now));

        $this->assertRefused('invalid_grant', fn () => $this->issuer->refresh($this->client, $first->refreshToken, $this->now));

        // The replay closed everything, the legitimate client's newest pair included.
        self::assertTrue($this->grant->isRevoked());
        self::assertNull($this->verifier->verify($second->accessToken, $this->now));
        $this->assertRefused('invalid_grant', fn () => $this->issuer->refresh($this->client, $second->refreshToken, $this->now));
    }

    public function testAnAccessTokenExpiresAfterAnHour(): void
    {
        $pair = $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, self::VERIFIER, null, $this->now);
        $later = $this->now->modify(\sprintf('+%d seconds', TokenIssuer::ACCESS_TTL_SECONDS));

        self::assertNull($this->verifier->verify($pair->accessToken, $later));
        // ...while the refresh token still buys a new one.
        self::assertNotNull($this->verifier->verify($this->issuer->refresh($this->client, $pair->refreshToken, $later)->accessToken, $later));
    }

    public function testRevokingTheGrantClosesEverything(): void
    {
        $pair = $this->issuer->exchangeCode($this->client, $this->code(), self::REDIRECT, self::VERIFIER, null, $this->now);
        $this->grant->revoke($this->now);

        self::assertNull($this->verifier->verify($pair->accessToken, $this->now));
        $this->assertRefused('invalid_grant', fn () => $this->issuer->refresh($this->client, $pair->refreshToken, $this->now));
    }

    private function code(): string
    {
        return $this->issuer->issueCode($this->grant, self::REDIRECT, Pkce::challengeOf(self::VERIFIER), self::RESOURCE, $this->now);
    }

    private function assertRefused(string $error, callable $attempt): void
    {
        try {
            $attempt();
            self::fail('The exchange was accepted.');
        } catch (OAuthException $exception) {
            self::assertSame($error, $exception->error);
        }
    }
}
