<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierOwned;
use App\Entity\Identity\User;
use App\Enum\Dossier\DossierKind;
use App\Repository\Identity\SchoolYearRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Regulatory\RegulatorySync;
use App\Tests\Support\BuildsSchool;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The cross test of step 7.5, on every route the router knows (README of the plan, § 8, « toute
 * ligne métier porte son dossier » and « 404, jamais 403 »): nobody reaches a dossier that is not
 * theirs, whatever the address, the method or the other parameters.
 *
 * - every route carrying `{dossier}`, with every method it accepts, asked on another student's
 *   dossier by a student of the same class and by a teacher who does not teach it: 404, and
 *   nothing written (the dossier is refused before any controller runs);
 * - every other route is in a closed list: public, development, the connector's OAuth protocol, the student's own space, or the
 *   teacher's space - which a student is refused, route by route, method by method;
 * - every DossierOwned entity: a row of one dossier is not found from another dossier's context,
 *   by its id or by a query - the filter, not the controllers, holds the isolation.
 *
 * A new route needs nothing here unless it opens a new space outside these.
 */
final class DossierIsolationTest extends WebTestCase
{
    use SavesDossiers;
    use BuildsSchool;
    use SignsIn;

    /** Paths outside a dossier anybody (or the development environment) answers. */
    private const array PUBLIC = ['/', '/login', '/logout', '/health', '/about', '/changelog'];

    /** The development and test routes (absent in production: ProductionRoutesTest). */
    private const string DEVELOPMENT = '#^/_(dev|design|error)(/|$)#';

    /**
     * The Claude connector (steps 10.11 and 10.12): the OAuth protocol - discovery, registration, token and the
     * public consent screen, which refuses a student itself (ConnectorOAuthFlowTest) - and its endpoint `/mcp`, whose
     * firewall opens to an OAuth access token alone and refuses a student's session with a 401 (McpServerTest).
     */
    private const string OAUTH = '#^/(oauth/|\\.well-known/oauth-|mcp$)#';

    /** The student's own space outside a dossier: their list and their aide-mémoire. */
    private const array STUDENT = ['/dossiers', '/dossiers/aide-memoire'];

    public function testNoRouteOpensAnotherStudentsDossier(): void
    {
        [$client, $ines, $theirs, $durand] = $this->school();
        $refused = [];
        foreach ($this->routes($client) as $name => $route) {
            if (!str_contains($route->getPath(), '{dossier}')) {
                continue;
            }
            foreach ([$ines, $durand] as $person) {
                $client->loginUser($person, 'main');
                foreach ($this->methods($route) as $method) {
                    $path = $this->path($route, (int) $theirs->getId());
                    $client->request($method, $path);
                    $status = $client->getResponse()->getStatusCode();
                    if (404 !== $status) {
                        $refused[] = \sprintf('%s %s (%s) as %s: %d', $method, $path, $name, $person->getLogin(), $status);
                    }
                }
            }
        }

        self::assertSame([], $refused, 'Une route ouvre le dossier d’un autre étudiant.');
    }

    public function testEveryOtherRouteIsInAKnownSpaceAndTheTeachersOneRefusesAStudent(): void
    {
        [$client, $ines] = $this->school();
        $client->loginUser($ines, 'main');
        $unknown = [];
        $opened = [];
        $teacherRoutes = 0;
        foreach ($this->routes($client) as $name => $route) {
            $path = $route->getPath();
            if (str_contains($path, '{dossier}') || 1 === preg_match(self::DEVELOPMENT, $path) || 1 === preg_match(self::OAUTH, $path) || \in_array($path, [...self::PUBLIC, ...self::STUDENT], true)) {
                continue;
            }
            if (!str_starts_with($path, '/teacher/') && '/teacher' !== $path) {
                $unknown[] = $name.' '.$path;
                continue;
            }
            ++$teacherRoutes;
            foreach ($this->methods($route) as $method) {
                $client->request($method, $this->path($route, 0));
                if (404 !== $client->getResponse()->getStatusCode()) {
                    $opened[] = \sprintf('%s %s: %d', $method, $path, $client->getResponse()->getStatusCode());
                }
            }
        }

        self::assertSame([], $unknown, 'Une route hors dossier n’appartient à aucun espace connu : la ranger, ou l’ajouter ici en connaissance de cause.');
        self::assertSame([], $opened, 'Un étudiant atteint une route de l’espace enseignant.');
        self::assertGreaterThan(50, $teacherRoutes);
    }

    public function testARowOfOneDossierIsNotFoundFromAnother(): void
    {
        [$client, , , , $mine] = $this->school();
        $container = $client->getContainer();
        // The demonstration holds rows of nearly every entity: they are the other dossier's.
        $at = new \DateTimeImmutable('2026-11-28 10:00');
        $container->get(RegulatorySync::class)->run($at);
        $container->get(DemoInstaller::class)->installTemplate('test', $at);
        $theirs = $container->get(DemoInstaller::class)->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $checked = 0;
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $class = $metadata->getName();
            if ($metadata->isMappedSuperclass || !is_subclass_of($class, DossierOwned::class)) {
                continue;
            }
            $id = $context->within($theirs, static fn (): mixed => $entityManager->createQueryBuilder()->select('x.id')->from($class, 'x')->setMaxResults(1)->getQuery()->getOneOrNullResult());
            if (!\is_array($id)) {
                continue;
            }
            $entityManager->clear();
            $found = $context->within($mine, static fn (): array => [
                $entityManager->find($class, $id['id']),
                $entityManager->createQueryBuilder()->select('x')->from($class, 'x')->where('x.id = :id')->setParameter('id', $id['id'])->getQuery()->getOneOrNullResult(),
            ]);
            self::assertSame([null, null], $found, $class.' : une ligne d’un autre dossier est lue.');
            ++$checked;
        }

        self::assertGreaterThan(40, $checked, 'Le dossier de démonstration porte des lignes de nombreuses entités.');
    }

    /**
     * Two students of BTS CG 1 with a dossier each (Théo's with its plan, journals… installed),
     * and a teacher of the field who does not teach that class.
     *
     * @return array{KernelBrowser, User, Dossier, User, Dossier}
     */
    private function school(): array
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->submitLogin($client, 'prof.durand');
        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');
        $martin = $this->account($client, 'prof.martin');
        \assert($martin instanceof User);
        $this->buildYear($client, $martin, 2026, true);
        $this->signOut($client);
        foreach (['theo.garnier', 'ines.morel'] as $login) {
            $this->submitLogin($client, $login);
            $this->signOut($client);
        }
        [$ines, $theo, $durand] = [$this->account($client, 'ines.morel'), $this->account($client, 'theo.garnier'), $this->account($client, 'prof.durand')];
        \assert($ines instanceof User && $theo instanceof User && $durand instanceof User);
        $year = $client->getContainer()->get(SchoolYearRepository::class)->findCurrent();
        $mine = $this->savedDossier(DossierKind::Student, $ines, $year);
        $theirs = $this->savedDossier(DossierKind::Student, $theo, $year, 'Scierie Théo');
        $this->installPlan($theirs);

        return [$client, $ines, $theirs, $durand, $mine];
    }

    /** @return array<string, Route> */
    private function routes(KernelBrowser $client): array
    {
        $router = $client->getContainer()->get(RouterInterface::class);

        return $router->getRouteCollection()->all();
    }

    /** @return list<string> the route's methods, GET for a route that takes any (HEAD rides on GET) */
    private function methods(Route $route): array
    {
        $methods = array_values(array_diff($route->getMethods(), ['HEAD']));

        return [] === $methods ? ['GET'] : $methods;
    }

    /** The route's path with `{dossier}` given, and every other parameter a value its requirement accepts. */
    private function path(Route $route, int $dossier): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($route, $dossier): string {
            if ('dossier' === $match[1]) {
                return (string) $dossier;
            }

            return $this->sample($route->getRequirement($match[1]) ?? '[^/]+');
        }, $route->getPath());
    }

    private function sample(string $requirement): string
    {
        foreach ([...explode('|', $requirement), '1', 'A1', 'a', '2026-01-01', '2026-01', 'DSN-2026-000001', '202601', '20260131', '2026', 't1', 'a.b', 'csv', 'x', 'AB', 'A', 'ab'] as $candidate) {
            if (1 === preg_match('#^(?:'.$requirement.')$#', $candidate)) {
                return $candidate;
            }
        }

        throw new \LogicException('No sample value for the requirement '.$requirement);
    }
}
