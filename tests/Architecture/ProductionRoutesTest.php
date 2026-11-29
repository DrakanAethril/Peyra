<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * The development doors do not exist in production (step 7.5): the sign-in without password
 * (`/_dev/login-as`, SignIn::withoutPassword()) and the design gallery (`/_design`), read from the
 * router of a kernel booted in the `prod` environment - the one the image runs - rather than from
 * the attributes, so that a route moved or renamed is still caught.
 */
final class ProductionRoutesTest extends TestCase
{
    public function testTheProductionRouterKnowsNoDevelopmentRoute(): void
    {
        $kernel = new Kernel('prod', false);
        $kernel->boot();
        try {
            $router = $kernel->getContainer()->get('router');
            $paths = array_map(static fn ($route): string => $route->getPath(), $router->getRouteCollection()->all());
        } finally {
            $kernel->shutdown();
        }

        self::assertNotEmpty($paths);
        self::assertContains('/login', $paths, 'Le routeur de production est bien lu.');
        $development = array_filter($paths, static fn (string $path): bool => 1 === preg_match('#^/_(dev|design|error|profiler|wdt)(/|$)#', $path));
        self::assertSame([], array_values($development), 'Une route de développement existe en production.');
        self::assertArrayNotHasKey('app_dev_login_as', $paths);
    }
}
