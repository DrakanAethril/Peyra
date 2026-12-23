<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Tests\Support\PreparesExam;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * A frozen exam dossier takes no write, whoever sends it (lot 6, step 6.1c): every route of the router
 * that carries `{dossier}` and writes (POST, PUT, PATCH, DELETE - or any method) is called on Inès's
 * dossier once she handed in, as Inès then as her teacher, the exam's author. Each answers 409 (the
 * exam's barrier) or, for the candidate, 404 (a module her mission closes) - never a 2xx, nor a 3xx to
 * a screen that would have written. A route added tomorrow is walked without being named here. The
 * candidate's own hand-in is exempt from the barrier: it is refused by its door (only the candidate,
 * with the page's token), a 404 here.
 */
final class ExamFrozenRoutesTest extends WebTestCase
{
    use PreparesExam;

    private const array WRITES = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function testNoRouteWritesIntoAFrozenExamDossier(): void
    {
        [$client, $session, $candidate] = $this->prepareExam();
        [$session, $candidate] = $this->startExam($client, $session, null);
        [, $candidate] = $this->submitExam($client, $session, $candidate);
        $dossierId = (int) $candidate->getDossier()?->getId();

        $routes = [];
        foreach ($client->getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $methods = [] === $route->getMethods() ? ['POST'] : array_values(array_intersect($route->getMethods(), self::WRITES));
            if ([] !== $methods && \in_array('dossier', $route->compile()->getPathVariables(), true)) {
                $routes[$name] = [$methods[0], self::address($route, $dossierId)];
            }
        }
        ksort($routes);
        self::assertGreaterThan(100, \count($routes), 'The router lost its dossier routes.');

        unset($routes['app_exam_submit']);
        // « Préparer l'archive » writes nothing in the dossier (step 6.4a): TakeAwayExamTest pins it.
        unset($routes['app_take_away_prepare']);
        foreach (['ines.morel' => [409, 404], 'prof.durand' => [409]] as $login => $allowed) {
            $this->examAs($client, $login);
            $answered = $this->walk($client, $routes);
            $wrong = array_filter($answered, static fn (int $status): bool => !\in_array($status, $allowed, true));
            self::assertSame([], $wrong, \sprintf('Routes that answered %s otherwise than %s on a frozen exam dossier.', $login, implode(' or ', $allowed)));
        }
    }

    /**
     * @param array<string, array{string, string}> $routes
     *
     * @return array<string, int> each route's status
     */
    private function walk(KernelBrowser $client, array $routes): array
    {
        $answered = [];
        foreach ($routes as $name => [$method, $address]) {
            $client->request($method, $address, ['_token' => 'x']);
            $answered[$name.' '.$method.' '.$address] = $client->getResponse()->getStatusCode();
        }

        return $answered;
    }

    /** The route's address on the dossier, every other variable given a value its requirement accepts. */
    private static function address(Route $route, int $dossierId): string
    {
        $path = $route->getPath();
        foreach ($route->compile()->getPathVariables() as $variable) {
            $value = 'dossier' === $variable ? (string) $dossierId : self::valueFor($route, $variable);
            $path = preg_replace('#\{'.$variable.'(<[^>]*>)?(\?[^}]*)?\}#', $value, $path) ?? $path;
        }

        return $path;
    }

    private static function valueFor(Route $route, string $variable): string
    {
        $default = $route->getDefault($variable);
        if (\is_string($default) || \is_int($default)) {
            return (string) $default;
        }
        $requirement = $route->getRequirement($variable) ?? '[^/]+';
        // A few shapes the dossier's addresses use: an id, an account, a code, a month, a day, a task key, a filing.
        $candidates = ['1', '401000', '6411', '2026-03', '2026-03-01', 't1', 'ACH', 'DSN-2026-000001', 'x'];
        foreach (explode('|', trim($requirement, '()')) as $alternative) {
            $candidates[] = (string) preg_replace('#[^A-Za-z0-9_-]#', '', $alternative);
        }
        foreach ($candidates as $candidate) {
            if ('' !== $candidate && 1 === preg_match('#^(?:'.$requirement.')$#', $candidate)) {
                return $candidate;
            }
        }

        return '1';
    }
}
