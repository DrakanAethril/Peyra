<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\ContentSecurityPolicyListener;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every HTML page carries its Content-Security-Policy (step 7.5): scripts of the origin and the
 * importmap's inline scripts by their hash, nothing else; a file or a JSON answer carries none.
 */
final class ContentSecurityPolicyListenerTest extends WebTestCase
{
    public function testAPageAllowsItsOwnInlineScriptsByTheirHashAndNothingElse(): void
    {
        $client = static::createClient();
        $client->request('GET', '/login');
        $policy = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        $html = (string) $client->getResponse()->getContent();

        $hashes = ContentSecurityPolicyListener::inlineScriptHashes($html);
        self::assertNotEmpty($hashes, 'The importmap writes inline scripts.');
        foreach ($hashes as $hash) {
            self::assertStringContainsString("'".$hash."'", $policy);
        }
        self::assertStringContainsString("script-src 'self' 'wasm-unsafe-eval' 'sha256-", $policy);
        self::assertStringNotContainsString('unsafe-inline\' \'sha', $policy);
        self::assertStringContainsString("object-src 'none'", $policy);
        self::assertStringContainsString("frame-ancestors 'self'", $policy);
    }

    public function testTheHashIsTheScriptsOwnText(): void
    {
        $html = '<script type="importmap">{"a":1}</script><script src="/app.js"></script><script type="module">import \'app\';</script><script type="module">import \'app\';</script>';

        self::assertSame([
            'sha256-'.base64_encode(hash('sha256', '{"a":1}', true)),
            'sha256-'.base64_encode(hash('sha256', "import 'app';", true)),
        ], ContentSecurityPolicyListener::inlineScriptHashes($html));
    }

    public function testAnAnswerThatIsNoPageCarriesNoPolicy(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        self::assertFalse($client->getResponse()->headers->has('Content-Security-Policy'));
    }

    public function testTheHubIsReachedWhereverItLives(): void
    {
        self::assertStringContainsString("connect-src 'self' https://hub.example:8443;", ContentSecurityPolicyListener::policy([], 'https://hub.example:8443'));
        self::assertStringContainsString("connect-src 'self';", ContentSecurityPolicyListener::policy([], null));
    }

    public function testAFormEndsOnTheOneOriginItsPageNames(): void
    {
        self::assertStringContainsString("form-action 'self';", ContentSecurityPolicyListener::policy([], null));
        self::assertStringContainsString("form-action 'self' http://127.0.0.1:53682;", ContentSecurityPolicyListener::policy([], null, 'http://127.0.0.1:53682'));
    }
}
