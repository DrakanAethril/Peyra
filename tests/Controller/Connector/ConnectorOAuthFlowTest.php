<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Controller\Connector\OAuthAuthorizeController;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\AdministrationEvent;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Identity\AdministrationAction;
use App\Repository\Connector\OAuthGrantRepository;
use App\Security\SignIn;
use App\Service\Connector\ConnectorPasswords;
use App\Service\Connector\ConnectorSetting;
use App\Service\Connector\OAuth\Pkce;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Claude connector's OAuth, end to end, the way claude.ai drives it (recopied from Formatool's
 * ClaudeConnectorOAuthFlowTest, adapted to Peyra): discovery → registration → consent by the
 * connector password → code → token → rotation, the replays that close a connection, and every
 * refusal of the consent screen (conception § 17.7.1 and § 17.7.8). /mcp itself is step 10.12's.
 */
final class ConnectorOAuthFlowTest extends WebTestCase
{
    use SignsIn;

    private const string REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CONNECTOR_PASSWORD = 'Connecteur-Claude#2026';
    private const string NOW = '2026-12-09 10:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testTheDiscoveryDocumentsPointAtEachOther(): void
    {
        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');
        self::assertResponseIsSuccessful();
        $resource = $this->json();
        self::assertSame('http://localhost/mcp', $resource['resource']);
        self::assertSame(['http://localhost'], $resource['authorization_servers']);

        $this->client->request('GET', '/.well-known/oauth-authorization-server');
        self::assertResponseIsSuccessful();
        $server = $this->json();
        self::assertSame('http://localhost', $server['issuer']);
        self::assertSame('http://localhost/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/token', $server['token_endpoint']);
        self::assertSame('http://localhost/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
        self::assertSame(['dossiers', 'offline_access'], $server['scopes_supported']);
    }

    public function testRegistrationRefusesARedirectOutsideTheListAndIsRateLimited(): void
    {
        $this->register(['https://evil.example/callback']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_redirect_uri', $this->json()['error']);

        for ($attempt = 1; $attempt <= 20; ++$attempt) {
            $this->register([self::REDIRECT], '192.0.2.77');
        }
        self::assertResponseStatusCodeSame(201);
        $this->register([self::REDIRECT], '192.0.2.77');
        self::assertResponseStatusCodeSame(429);
    }

    public function testTheWholeFlowIssuesRotatingTokensAndAReplayClosesTheConnection(): void
    {
        // prof.martin is an administrator: the connector is open to him at delivery.
        $martin = $this->teacher('prof.martin');
        $this->choosePassword($martin);
        $tokens = $this->authorizeAndExchange('prof.martin', $this->registeredClient());

        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame(3600, $tokens['expires_in']);
        self::assertSame('dossiers offline_access', $tokens['scope']);
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);
        self::assertStringStartsWith('pyat_', $tokens['access_token']);
        self::assertStringStartsWith('pyrt_', $tokens['refresh_token']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $clientId = $this->grantOf($martin)->getClient()->getClientId();
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        $second = $this->json();
        self::assertNotSame($tokens['refresh_token'], $second['refresh_token']);
        self::assertFalse($this->grantOf($martin)->isRevoked());

        // The rotated refresh token presented again: the whole connection closes.
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $this->json()['error']);
        self::assertTrue($this->grantOf($martin)->isRevoked());
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testACodeExchangedTwiceClosesTheConnection(): void
    {
        $martin = $this->teacher('prof.martin');
        $this->choosePassword($martin);
        $clientId = $this->registeredClient();
        $code = $this->authorize('prof.martin', $clientId);

        $this->exchange($code, $clientId);
        self::assertResponseIsSuccessful();
        $this->exchange($code, $clientId);
        self::assertResponseStatusCodeSame(400);
        self::assertTrue($this->grantOf($martin)->isRevoked());
    }

    public function testTheConsentPageMayEndOnTheClientsOrigin(): void
    {
        $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($this->registeredClient()));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString("form-action 'self' https://claude.ai;", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSelectorExists('input[name="login"][value=""]');
    }

    public function testAStudentSignedInIsRefused(): void
    {
        $clientId = $this->registeredClient();
        $this->submitLogin($this->client, 'ines.morel');
        $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($clientId));

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('#connector-refusal', OAuthAuthorizeController::STUDENT);
        self::assertSelectorNotExists('input[name="connector_password"]');
    }

    public function testAnImpersonationSessionIsRefused(): void
    {
        $durand = $this->teacher('prof.durand');
        $clientId = $this->registeredClient();
        $this->submitLogin($this->client, 'prof.martin');
        $this->client->request('GET', '/?_switch_user='.urlencode($durand->getUserIdentifier()));
        $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($clientId));

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('#connector-refusal', 'en tant que');
        // And « Connexions à Claude » does not exist for an impersonation.
        $this->client->request('GET', '/teacher/connector');
        self::assertResponseStatusCodeSame(404);
    }

    public function testATeacherWithoutAConnectorPasswordIsSentToChooseItAndBroughtBack(): void
    {
        $clientId = $this->registeredClient();
        $this->submitLogin($this->client, 'prof.martin');
        $crawler = $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($clientId));

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->selectButton('Autoriser'));
        self::assertSelectorExists('a[href="/teacher/connector"]');

        $crawler = $this->client->request('GET', '/teacher/connector');
        $this->client->submit($crawler->selectButton('Choisir ce mot de passe')->form([
            'password' => self::CONNECTOR_PASSWORD,
            'password_confirmation' => self::CONNECTOR_PASSWORD,
        ]));

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('http://localhost/oauth/authorize?', $location);
        self::assertStringContainsString('client_id='.$clientId, $location);
        self::assertStringContainsString('state=xyz', $location);
        $crawler = $this->client->request('GET', $location);
        self::assertSelectorExists('input[name="login"][value="prof.martin"]');
        $this->client->submit($crawler->selectButton('Autoriser')->form(['connector_password' => self::CONNECTOR_PASSWORD]));
        self::assertStringStartsWith(self::REDIRECT.'?code=', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testNoPasswordAWrongOneAndAnUnknownAccountReadTheSame(): void
    {
        $this->teacher('prof.martin');
        $clientId = $this->registeredClient();

        foreach ([['prof.martin', self::CONNECTOR_PASSWORD], ['personne.inconnue', self::CONNECTOR_PASSWORD], ['ines.morel', 'peyra-dev']] as [$login, $password]) {
            $this->consent($clientId, $login, $password);
            self::assertResponseStatusCodeSame(401);
            self::assertSelectorTextContains('#connector-error', OAuthAuthorizeController::REFUSED);
        }

        $this->choosePassword($this->teacher('prof.martin'));
        $this->consent($clientId, 'prof.martin', 'Mauvais-Essai#2026');
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorTextContains('#connector-error', OAuthAuthorizeController::REFUSED);
        self::assertSame([], $this->grantsOf($this->teacher('prof.martin')));
    }

    public function testATeacherTheConnectorIsClosedToIsRefusedAfterTheirPassword(): void
    {
        // prof.durand is no administrator: « administrateurs seulement » closes it to him.
        $durand = $this->teacher('prof.durand');
        $this->choosePassword($durand);
        $this->consent($this->registeredClient(), 'prof.durand', self::CONNECTOR_PASSWORD);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('#connector-error', 'ne vous est pas ouvert');
        self::assertSame([], $this->grantsOf($durand));

        // Opened to every teacher, the same password goes through.
        $this->client->getContainer()->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $this->teacher('prof.martin'), new \DateTimeImmutable(self::NOW));
        $this->entityManager()->flush();
        self::assertStringStartsWith('pyac_', $this->authorize('prof.durand', $this->registeredClient()));
    }

    public function testTheDirectoryPasswordIsRefusedWhenChosenAndWhenItBecameTheConnectorOne(): void
    {
        $this->directory($this->client)->setPassword('prof.martin', 'Etablissement#2026');
        $martin = $this->teacher('prof.martin');
        $this->submitLogin($this->client, 'prof.martin', 'Etablissement#2026');
        $crawler = $this->client->request('GET', '/teacher/connector');
        $this->client->submit($crawler->selectButton('Choisir ce mot de passe')->form([
            'password' => 'Etablissement#2026',
            'password_confirmation' => 'Etablissement#2026',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.px-field__error', 'celui de votre compte de l’établissement');
        self::assertNull($this->client->getContainer()->get(ConnectorPasswords::class)->find($martin));

        $this->choosePassword($martin);
        // He later changes his establishment password to the connector one.
        $this->directory($this->client)->setPassword('prof.martin', self::CONNECTOR_PASSWORD);
        $this->consent($this->registeredClient(), 'prof.martin', self::CONNECTOR_PASSWORD);
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorTextContains('#connector-error', 'est devenu celui de votre compte');
        self::assertSame([], $this->grantsOf($martin));
    }

    public function testADirectoryThatDoesNotAnswerRefuses(): void
    {
        $this->choosePassword($this->teacher('prof.martin'));
        $clientId = $this->registeredClient();
        $this->directory($this->client)->takeDown();
        $this->consent($clientId, 'prof.martin', self::CONNECTOR_PASSWORD);

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('#connector-error', 'impossible');
    }

    public function testChangingTheConnectorPasswordClosesEveryConnection(): void
    {
        $martin = $this->teacher('prof.martin');
        $this->choosePassword($martin);
        $tokens = $this->authorizeAndExchange('prof.martin', $this->registeredClient());

        $this->submitLogin($this->client, 'prof.martin');
        $crawler = $this->client->request('GET', '/teacher/connector');
        self::assertSelectorTextContains('table', 'Claude');
        $this->client->submit($crawler->selectButton('Changer le mot de passe')->form([
            'password' => 'Autre-Secret#2027',
            'password_confirmation' => 'Autre-Secret#2027',
        ]));
        self::assertResponseRedirects('/teacher/connector');

        self::assertTrue($this->grantOf($martin)->isRevoked());
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $this->grantOf($martin)->getClient()->getClientId()]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testGuessingTheConnectorPasswordIsCappedPerAccount(): void
    {
        $this->choosePassword($this->teacher('prof.martin'));
        $clientId = $this->registeredClient();
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            // A new address each time: the cap that matters is the account's.
            $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.'.$attempt);
            $this->consent($clientId, 'prof.martin', 'Mauvais-Essai#'.$attempt);
            self::assertResponseStatusCodeSame(401);
        }

        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.99');
        $this->consent($clientId, 'prof.martin', self::CONNECTOR_PASSWORD);
        self::assertResponseStatusCodeSame(429);
    }

    public function testRefusingSendsTheClientAnAccessDenied(): void
    {
        $crawler = $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($this->registeredClient()));
        $this->client->submit($crawler->selectButton('Refuser')->form());

        self::assertStringStartsWith(self::REDIRECT.'?error=access_denied&state=xyz', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAnUnknownRedirectIsShownRatherThanFollowed(): void
    {
        $clientId = $this->registeredClient();
        $this->client->request('GET', '/oauth/authorize?'.str_replace(urlencode(self::REDIRECT), urlencode('https://claude.ai/elsewhere'), $this->authorizationQuery($clientId)));

        self::assertResponseStatusCodeSame(400);
        self::assertNull($this->client->getResponse()->headers->get('Location'));
    }

    public function testTheAdministrationSetsTheAccessAndRevokesAConnection(): void
    {
        $martin = $this->teacher('prof.martin');
        $this->choosePassword($martin);
        $this->authorizeAndExchange('prof.martin', $this->registeredClient());

        $this->submitLogin($this->client, 'prof.martin');
        $crawler = $this->client->request('GET', '/teacher/admin/connector');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="access"][value="administrators"][checked]');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(['access' => 'teachers']));
        self::assertResponseRedirects('/teacher/admin/connector');
        self::assertSame(ConnectorAccess::Teachers, $this->client->getContainer()->get(ConnectorSetting::class)->current());

        $crawler = $this->client->request('GET', '/teacher/admin/connector');
        $this->client->submit($crawler->filter('form[action$="/revoke"]')->form());
        self::assertResponseRedirects('/teacher/admin/connector');
        self::assertTrue($this->grantOf($martin)->isRevoked());

        $actions = array_map(static fn (AdministrationEvent $event): AdministrationAction => $event->getAction(), $this->entityManager()->getRepository(AdministrationEvent::class)->findBy([], ['id' => 'ASC']));
        self::assertContains(AdministrationAction::ConnectorAccessChanged, $actions);
        // An administrator revoking their own connection is a teacher's gesture, not the administration's.
        self::assertNotContains(AdministrationAction::ConnectorConnectionRevoked, $actions);
    }

    public function testATeacherRevokesTheirOwnConnectionAndNobodyElses(): void
    {
        $this->client->getContainer()->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $this->teacher('prof.martin'), new \DateTimeImmutable(self::NOW));
        $this->entityManager()->flush();
        $martin = $this->teacher('prof.martin');
        $this->choosePassword($martin);
        $this->authorizeAndExchange('prof.martin', $this->registeredClient());
        $grant = $this->grantOf($martin);

        $this->submitLogin($this->client, 'prof.durand');
        $this->client->request('GET', '/teacher/connector');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('table');
        $this->client->request('POST', '/teacher/connector/connections/'.$grant->getId().'/revoke', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->grantOf($martin)->isRevoked());
    }

    private function teacher(string $login): User
    {
        return $this->client->getContainer()->get(SignIn::class)->withoutPassword($login, null);
    }

    /** A request in between clears the entity manager: the account is read again by its login. */
    private function choosePassword(User $teacher): void
    {
        $fresh = $this->account($this->client, $teacher->getLogin());
        self::assertNotNull($fresh);
        $this->client->getContainer()->get(ConnectorPasswords::class)->set($fresh, self::CONNECTOR_PASSWORD, new \DateTimeImmutable(self::NOW));
    }

    /** @return array<string, mixed> */
    private function authorizeAndExchange(string $login, string $clientId): array
    {
        $code = $this->authorize($login, $clientId);
        $this->exchange($code, $clientId);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** Signs in on the consent screen, nobody signed in to Peyra; returns the code sent back. */
    private function authorize(string $login, string $clientId): string
    {
        $this->consent($clientId, $login, self::CONNECTOR_PASSWORD);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT.'?code=', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('xyz', $query['state'] ?? null);
        self::assertSame('http://localhost', $query['iss'] ?? null);
        $code = $query['code'] ?? null;
        self::assertIsString($code);
        self::assertStringStartsWith('pyac_', $code);

        return $code;
    }

    private function consent(string $clientId, string $login, string $password): void
    {
        $crawler = $this->client->request('GET', '/oauth/authorize?'.$this->authorizationQuery($clientId));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Autoriser')->form(['login' => $login, 'connector_password' => $password]));
    }

    private function exchange(string $code, string $clientId): void
    {
        $this->client->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            'client_id' => $clientId,
            'resource' => 'http://localhost/mcp',
        ]);
    }

    private function authorizationQuery(string $clientId): string
    {
        return http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => Pkce::challengeOf(self::VERIFIER),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => 'dossiers offline_access',
            'resource' => 'http://localhost/mcp',
        ]);
    }

    private function registeredClient(): string
    {
        $this->register([self::REDIRECT]);
        self::assertResponseStatusCodeSame(201);
        $clientId = $this->json()['client_id'] ?? null;
        self::assertIsString($clientId);

        return $clientId;
    }

    /** @param list<string> $redirectUris */
    private function register(array $redirectUris, string $address = '192.0.2.200'): void
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $address], content: (string) json_encode([
            'client_name' => 'Claude',
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => 'none',
        ]));
    }

    private function grantOf(User $user): OAuthGrant
    {
        $grant = $this->client->getContainer()->get(OAuthGrantRepository::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(OAuthGrant::class, $grant);
        $this->entityManager()->refresh($grant);

        return $grant;
    }

    /** @return list<OAuthGrant> */
    private function grantsOf(User $user): array
    {
        return $this->client->getContainer()->get(OAuthGrantRepository::class)->findBy(['user' => $user]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
