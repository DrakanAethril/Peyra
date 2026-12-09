<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The Content-Security-Policy of every HTML page (step 7.5; DECISIONS 0.5b had left it here): the
 * page runs only the scripts of its own origin - the importmap's modules, sql.js and its
 * WebAssembly for the query tool - and the two inline scripts the importmap writes, allowed by
 * their hash rather than a nonce: their text is the same from one page to the next, so Turbo, which
 * keeps the head of the first page, never sees a script it would run again. Styles allow inline
 * `style` attributes (a few templates set a width); frames, forms, images and fonts stay on the
 * origin; the Mercure hub is added when it lives elsewhere. Another listener's own header is left
 * as it is.
 *
 * One page posts a form that ends elsewhere: the Claude connector's consent screen, whose answer is
 * a redirect to the client (claude.ai, or the loopback of Claude Code) - and browsers hold a
 * redirect after a POST to `form-action` too. That page names the one origin it sends to in the
 * request attribute FORM_ACTION_ATTRIBUTE, and only that origin is added.
 */
final readonly class ContentSecurityPolicyListener
{
    /** A request attribute: the origin (scheme://host[:port]) the page's form may also end on. */
    public const string FORM_ACTION_ATTRIBUTE = '_csp_form_action';

    public function __construct(
        #[Autowire(env: 'default::MERCURE_PUBLIC_URL')]
        private ?string $hubUrl = null,
    ) {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -900)]
    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$event->isMainRequest() || $response->headers->has('Content-Security-Policy') || !str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return;
        }
        $content = $response->getContent();
        if (false === $content) {
            return;
        }
        $formTarget = $event->getRequest()->attributes->get(self::FORM_ACTION_ATTRIBUTE);
        $formAction = self::origin(\is_string($formTarget) ? $formTarget : null);
        $response->headers->set('Content-Security-Policy', self::policy(self::inlineScriptHashes($content), self::origin($this->hubUrl), $formAction));
    }

    /**
     * @param list<string> $hashes 'sha256-…' sources
     */
    public static function policy(array $hashes, ?string $hubOrigin, ?string $formActionOrigin = null): string
    {
        $connect = null === $hubOrigin ? "'self'" : "'self' ".$hubOrigin;

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'wasm-unsafe-eval'".implode('', array_map(static fn (string $hash): string => " '".$hash."'", $hashes)),
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            'connect-src '.$connect,
            "frame-src 'self'",
            "frame-ancestors 'self'",
            "form-action 'self'".(null === $formActionOrigin ? '' : ' '.$formActionOrigin),
            "base-uri 'self'",
            "object-src 'none'",
        ]);
    }

    /** @return list<string> the 'sha256-…' of each inline script of the page, in order, once each */
    public static function inlineScriptHashes(string $html): array
    {
        preg_match_all('#<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is', $html, $matches);
        $hashes = [];
        foreach ($matches[1] as $script) {
            $hashes[] = 'sha256-'.base64_encode(hash('sha256', $script, true));
        }

        return array_values(array_unique($hashes));
    }

    /** The scheme, host and port of the hub's public address; null when it is relative or absent. */
    private static function origin(?string $url): ?string
    {
        $parts = parse_url((string) $url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
