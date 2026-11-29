<?php

declare(strict_types=1);

namespace App\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;

/**
 * Writes down why somebody signed in lands back on the sign-in page without having asked to (the
 * « déconnecté au bout de vingt secondes » of 2026-11-29): production keeps errors only, and none of
 * these is one. Channel `auth`, kept in production (config/packages/monolog.yaml).
 *
 * Before the firewall reads the session, it notes what the browser brought: a session cookie or
 * not, whether the server still knows it (with `session.use_strict_mode`, an unknown id is replaced
 * by a new one), whether that session still held a sign-in. When the answer is a redirect to the
 * sign-in page, one line says which of the three failed, with the path, the method and whether it
 * was a Turbo prefetch. Symfony's own « the user has changed » is written too. Nothing secret: no
 * cookie value, a short hash of the session id only.
 */
final readonly class SignOutJournalListener
{
    private const string SEEN = '_peyra_sign_out_seen';

    /** Where the `main` firewall keeps its token in the session (ContextListener). */
    private const string TOKEN_KEY = '_security_main';

    public function __construct(
        #[Autowire(service: 'monolog.logger.auth')] private LoggerInterface $logger,
    ) {
    }

    /** After the session listener (128), before the firewall (8) reads the token. */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 9)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        $cookie = $request->cookies->get($session->getName());
        if (!\is_string($cookie) || '' === $cookie) {
            $request->attributes->set(self::SEEN, ['cookie' => false, 'known' => false, 'signedIn' => false, 'id' => '']);

            return;
        }
        $session->start();
        $request->attributes->set(self::SEEN, [
            'cookie' => true,
            'known' => $session->getId() === $cookie,
            'signedIn' => $session->has(self::TOKEN_KEY),
            'id' => substr(hash('sha256', $cookie), 0, 8),
        ]);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (!$event->isMainRequest() || !$response instanceof RedirectResponse || '/login' !== parse_url($response->getTargetUrl(), \PHP_URL_PATH) || '/login' === $request->getPathInfo()) {
            return;
        }
        $seen = $request->attributes->get(self::SEEN);
        if (!\is_array($seen) || true !== ($seen['cookie'] ?? null)) {
            // Somebody arriving without any session: a first visit, not a sign-out.
            return;
        }
        $cause = match (true) {
            true !== ($seen['known'] ?? null) => 'session inconnue du serveur (cookie présenté, session introuvable)',
            true !== ($seen['signedIn'] ?? null) => 'session connue mais sans connexion',
            default => 'connexion retirée pendant la requête (utilisateur refusé ou changé)',
        };
        $this->logger->warning('Renvoyé vers la connexion : {cause}', [
            'cause' => $cause,
            'session' => $seen['id'] ?? '',
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'prefetch' => self::isPrefetch($request->headers->all()),
            'turbo_frame' => $request->headers->get('Turbo-Frame'),
            'referer' => parse_url((string) $request->headers->get('Referer'), \PHP_URL_PATH),
            'user_agent' => $request->headers->get('User-Agent'),
        ]);
    }

    #[AsEventListener]
    public function onTokenDeauthenticated(TokenDeauthenticatedEvent $event): void
    {
        $this->logger->warning('Connexion retirée par Symfony : le compte rechargé ne correspond plus à celui de la session', [
            'user' => $event->getOriginalToken()->getUserIdentifier(),
            'roles_in_session' => $event->getOriginalToken()->getRoleNames(),
            'path' => $event->getRequest()->getPathInfo(),
        ]);
    }

    /** @param array<string, list<string|null>> $headers */
    private static function isPrefetch(array $headers): bool
    {
        foreach (['x-sec-purpose', 'sec-purpose', 'purpose', 'x-purpose'] as $name) {
            foreach ($headers[$name] ?? [] as $value) {
                if (null !== $value && str_contains(strtolower($value), 'prefetch')) {
                    return true;
                }
            }
        }

        return false;
    }
}
