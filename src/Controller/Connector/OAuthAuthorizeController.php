<?php

declare(strict_types=1);

namespace App\Controller\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorSignIn;
use App\EventListener\ContentSecurityPolicyListener;
use App\Repository\Connector\OAuthClientRepository;
use App\Service\Connector\ConnectorConnections;
use App\Service\Connector\ConnectorPasswords;
use App\Service\Connector\ConnectorSetting;
use App\Service\Connector\OAuth\ConnectorScope;
use App\Service\Connector\OAuth\ConnectorUrls;
use App\Service\Connector\OAuth\Pkce;
use App\Service\Connector\OAuth\RedirectUriPolicy;
use App\Service\Connector\OAuth\TokenIssuer;
use App\Service\Identity\DirectoryUnavailable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The consent screen of the Claude connector - the one moment a teacher, and not a client, decides
 * (recopied from Formatool's AuthorizeController, conception § 17.7.1 and § 17.7.8).
 *
 * **It identifies by the Peyra login and the connector password**, never by the directory password
 * and never by the Peyra session open in the browser: the session only prefills the login. So the
 * screen is public (`access_control`), sits on `main` only to read a session when there is one, and a
 * teacher signed in who has not chosen a connector password yet is sent to « Connexions à Claude »
 * to choose it, then brought back here.
 *
 * Refused, each with its own sentence: a student signed in, a « Se connecter en tant que » session,
 * a teacher to whom the setting closes the connector, a directory that does not answer, a connector
 * password that has since become the directory password. Refused with one sentence for all, so that
 * nobody learns which accounts exist: a wrong password, an unknown account, an account the entry
 * rule no longer lets in, a teacher with no connector password.
 *
 * The request is checked twice, on display and on submission, because the form carries it back in
 * hidden fields. Two kinds of refusal, and the order matters (RFC 6749 § 4.1.2.1): as long as the
 * client and its redirect URI are not both established, the error is shown **here** - sending it to
 * an unverified address would make this screen an open redirector. Once they are, protocol errors go
 * back to the client.
 */
final class OAuthAuthorizeController extends AbstractController
{
    /** The authorisation request a teacher left to choose their connector password, to be resumed. */
    public const string RETURN_SESSION_KEY = 'connector_authorize_return';

    public const string REFUSED = 'Identifiant ou mot de passe du connecteur incorrect.';
    public const string STUDENT = 'Le connecteur est réservé aux enseignants.';
    public const string IMPERSONATING = 'Vous êtes connecté « en tant que » une autre personne : revenez à votre compte avant d’autoriser Claude.';
    public const string CLOSED = 'Le connecteur Claude ne vous est pas ouvert. Un administrateur de Peyra en décide (Paramètres › Administration › Connecteur Claude).';
    public const string BECAME_DIRECTORY_PASSWORD = 'Ce mot de passe est devenu celui de votre compte de l’établissement : choisissez-en un nouveau pour le connecteur dans « Connexions à Claude ».';
    public const string THROTTLED = 'Trop de tentatives. Réessayez dans quelques minutes.';

    #[Route(path: '/oauth/authorize', name: 'app_oauth_authorize', methods: ['GET', 'POST'])]
    public function authorize(
        Request $request,
        OAuthClientRepository $clients,
        RedirectUriPolicy $redirectUris,
        ConnectorUrls $urls,
        TokenIssuer $issuer,
        ConnectorPasswords $passwords,
        ConnectorSetting $setting,
        ConnectorConnections $connections,
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        #[Target('connector_sign_in')] RateLimiterFactoryInterface $limiter,
    ): Response {
        $parameters = $request->isMethod('POST') ? $request->request : $request->query;
        $client = $clients->findOneByClientId($this->parameter($parameters, 'client_id'));
        $redirectUri = $this->parameter($parameters, 'redirect_uri');

        if (!$client instanceof OAuthClient || '' === $redirectUri || !$redirectUris->matches($client->getRedirectUris(), $redirectUri)) {
            return $this->render('connector/authorize_error.html.twig', [], new Response('', Response::HTTP_BAD_REQUEST));
        }

        $state = $this->parameter($parameters, 'state');
        $back = fn (string $error): RedirectResponse => $this->backToClient($redirectUri, ['error' => $error, 'state' => $state, 'iss' => $urls->issuer()]);

        if ('code' !== $this->parameter($parameters, 'response_type')) {
            return $back('unsupported_response_type');
        }

        $challenge = $this->parameter($parameters, 'code_challenge');
        if (Pkce::METHOD !== $this->parameter($parameters, 'code_challenge_method') || !Pkce::isValidChallenge($challenge)) {
            return $back('invalid_request');
        }

        $scope = ConnectorScope::normalize($this->parameter($parameters, 'scope'));
        if (null === $scope) {
            return $back('invalid_scope');
        }

        // RFC 8707: a client may name the resource it wants a token for. This server protects exactly
        // one, and a token asked for somewhere else is refused rather than issued for /mcp anyway.
        $resource = $this->parameter($parameters, 'resource');
        if ('' !== $resource && $resource !== $urls->mcpUrl()) {
            return $back('invalid_target');
        }

        // The form posts here, and its answer is a redirect to the client: the page's CSP must let
        // the form end on that one origin.
        $request->attributes->set(ContentSecurityPolicyListener::FORM_ACTION_ATTRIBUTE, $redirectUri);

        $authorization = [
            'response_type' => 'code',
            'client_id' => $client->getClientId(),
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'code_challenge_method' => Pkce::METHOD,
            'scope' => $scope,
            'state' => $state,
            'resource' => $resource,
        ];

        $now = $clock->now();
        $viewer = $this->getUser();
        $sessionUser = $viewer instanceof User ? $viewer : null;
        // Refusals the session alone decides, on display as on submission: nothing to type.
        $blocked = match (true) {
            null === $sessionUser => null,
            $this->isGranted('IS_IMPERSONATOR') => self::IMPERSONATING,
            !$sessionUser->isTeacher() => self::STUDENT,
            !$setting->opensTo($sessionUser) => self::CLOSED,
            default => null,
        };
        $needsPassword = null === $blocked && null !== $sessionUser && null === $passwords->find($sessionUser);

        $screen = fn (?string $error = null, int $status = Response::HTTP_OK, string $login = ''): Response => $this->render('connector/authorize.html.twig', [
            'client' => $client,
            'redirectHost' => parse_url($redirectUri, \PHP_URL_HOST),
            'authorization' => $authorization,
            'blocked' => $blocked,
            'needsPassword' => $needsPassword,
            'login' => '' !== $login ? $login : ($sessionUser?->getLogin() ?? ''),
            'error' => $error,
        ], new Response('', $status));

        if (null !== $blocked) {
            return $screen(status: Response::HTTP_FORBIDDEN);
        }

        if (!$request->isMethod('POST')) {
            if ($needsPassword) {
                // Where « Connexions à Claude » sends them back once the password is chosen - kept on
                // the server, so that page can only ever return to an authorisation request.
                $request->getSession()->set(self::RETURN_SESSION_KEY, $request->getUri());
            }

            return $screen();
        }

        if (!$this->isCsrfTokenValid('oauth_authorize', $this->parameter($parameters, '_token'))) {
            return $screen('La page a expiré. Saisissez de nouveau votre mot de passe du connecteur.', Response::HTTP_BAD_REQUEST);
        }

        if ('allow' !== $this->parameter($parameters, 'decision')) {
            return $back('access_denied');
        }

        $login = $this->parameter($parameters, 'login');
        foreach (['ip:'.$request->getClientIp(), 'login:'.mb_strtolower($login)] as $key) {
            if (!$limiter->create($key)->consume()->isAccepted()) {
                return $screen(self::THROTTLED, Response::HTTP_TOO_MANY_REQUESTS, $login);
            }
        }

        try {
            $attempt = $passwords->check($login, $request->request->getString('connector_password'), $now);
        } catch (DirectoryUnavailable) {
            return $screen(ConnectorPasswords::DIRECTORY_DOWN, Response::HTTP_SERVICE_UNAVAILABLE, $login);
        }

        if (ConnectorSignIn::SameAsDirectoryPassword === $attempt->outcome) {
            return $screen(self::BECAME_DIRECTORY_PASSWORD, Response::HTTP_UNAUTHORIZED, $login);
        }

        // Wrong password, unknown or refused account, no connector password chosen: one answer for
        // all, so the screen tells nobody which accounts exist or have a password.
        if (!$attempt->isAccepted()) {
            return $screen(self::REFUSED, Response::HTTP_UNAUTHORIZED, $login);
        }

        $teacher = $attempt->user;
        if (!$setting->opensTo($teacher)) {
            return $screen(self::CLOSED, Response::HTTP_FORBIDDEN, $login);
        }

        $grant = $connections->grant($teacher, $client, $scope, $now);
        $code = $issuer->issueCode($grant, $redirectUri, $challenge, '' === $resource ? null : $resource, $now);
        $entityManager->flush();

        return $this->backToClient($redirectUri, ['code' => $code, 'state' => $state, 'iss' => $urls->issuer()]);
    }

    private function parameter(InputBag $parameters, string $key): string
    {
        $value = $parameters->get($key);

        return \is_string($value) ? trim($value) : '';
    }

    /** @param array<string, string> $parameters */
    private function backToClient(string $redirectUri, array $parameters): RedirectResponse
    {
        // An empty `state` is dropped rather than sent back empty: the client did not send one.
        $query = http_build_query(array_filter($parameters, static fn (string $value): bool => '' !== $value), '', '&', \PHP_QUERY_RFC3986);

        return new RedirectResponse($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').$query);
    }
}
