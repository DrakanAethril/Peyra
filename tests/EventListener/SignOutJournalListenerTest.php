<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\SignOutJournalListener;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** An unasked return to the sign-in page is written down with its cause; anything else is not. */
final class SignOutJournalListenerTest extends TestCase
{
    public function testASessionTheServerNoLongerKnows(): void
    {
        self::assertSame(['session inconnue du serveur (cookie présenté, session introuvable)'], $this->causesFor('stale-id', 'fresh-id', false, '/login'));
    }

    public function testAKnownSessionWithoutItsSignIn(): void
    {
        self::assertSame(['session connue mais sans connexion'], $this->causesFor('same-id', 'same-id', false, '/login'));
    }

    public function testASignInTakenAwayDuringTheRequest(): void
    {
        self::assertSame(['connexion retirée pendant la requête (utilisateur refusé ou changé)'], $this->causesFor('same-id', 'same-id', true, '/login'));
    }

    public function testNothingIsWrittenForAFirstVisitNorForAnotherRedirect(): void
    {
        self::assertSame([], $this->causesFor(null, 'new-id', false, '/login'));
        self::assertSame([], $this->causesFor('same-id', 'same-id', true, '/d/3/accounting'));
    }

    /** @return list<string> the causes written */
    private function causesFor(?string $cookie, string $serverId, bool $signedIn, string $target): array
    {
        $handler = new TestHandler();
        $listener = new SignOutJournalListener(new Logger('auth', [$handler]));
        $storage = new MockArraySessionStorage();
        $storage->setId($serverId);
        $session = new Session($storage);
        if ($signedIn) {
            $session->set('_security_main', 'token');
        }
        $request = Request::create('/d/3/bank/reconciliation');
        $request->setSession($session);
        if (null !== $cookie) {
            $request->cookies->set($session->getName(), $cookie);
        }
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new RedirectResponse($target, Response::HTTP_FOUND)));

        return array_map(static fn ($record): string => \is_string($record->context['cause'] ?? null) ? $record->context['cause'] : $record->message, $handler->getRecords());
    }
}
