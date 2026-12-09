<?php

declare(strict_types=1);

namespace App\Tests\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\DossierKind;
use App\Tests\Support\SavesDossiers;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A template a construction « Avec Claude » makes (lot 10, step 10.6a), on the screens: while built or checked its
 * author opens it and no route of the dossier writes into it (404, like a Sage deposit); to correct or to review, the
 * author works in it again; a colleague never opens it.
 */
final class BuildReadOnlyScreenTest extends WebTestCase
{
    use SavesDossiers;
    use SignsIn;

    public function testWhileBuiltOrCheckedNoRouteWritesIntoIt(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $template = $this->template($client, DossierBuildState::Building);
        $id = (int) $template->getId();

        $client->request('GET', '/d/'.$id);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/d/'.$id.'/company');
        self::assertResponseIsSuccessful();

        foreach ([DossierBuildState::Building, DossierBuildState::Checking] as $state) {
            $this->enter($client, $id, $state);
            $written = [];
            foreach ($client->getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
                if (!str_starts_with($route->getPath(), '/d/{dossier}')) {
                    continue;
                }
                foreach (array_diff($route->getMethods() ?: ['POST'], ['GET', 'HEAD']) as $method) {
                    $path = (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => 'dossier' === $match[1] ? (string) $id : ('date' === $match[1] ? '2026-03-31' : '1'), $route->getPath());
                    $client->request($method, $path, ['_token' => 'x']);
                    if (404 !== $client->getResponse()->getStatusCode()) {
                        $written[] = $method.' '.$name.': '.$client->getResponse()->getStatusCode();
                    }
                }
            }
            self::assertSame([], $written, 'A route writes into a template under construction ('.$state->value.').');
        }
    }

    public function testToCorrectOrToReviewItsAuthorWorksInIt(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $id = (int) $this->template($client, DossierBuildState::ToCorrect)->getId();

        foreach ([DossierBuildState::ToCorrect, DossierBuildState::ToReview] as $state) {
            $this->enter($client, $id, $state);
            $token = (string) $client->request('GET', '/d/'.$id.'/company')->filter('#company-form input[name=_token]')->attr('value');
            $client->request('POST', '/d/'.$id.'/company', ['_token' => $token]);
            self::assertNotSame(404, $client->getResponse()->getStatusCode(), $state->value);
        }
    }

    public function testAColleagueNeverOpensIt(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $id = (int) $this->template($client, DossierBuildState::Building)->getId();
        $this->signOut($client);
        $this->submitLogin($client, 'prof.martin');

        $client->request('GET', '/d/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    private function template(KernelBrowser $client, DossierBuildState $state): Dossier
    {
        $this->submitLogin($client, 'prof.durand');
        $author = $this->account($client, 'prof.durand') ?? throw new \LogicException('prof.durand signed in.');
        $template = $this->savedDossier(DossierKind::Template, $author);
        $this->installPlan($template);
        $this->enter($client, (int) $template->getId(), $state);

        return $template;
    }

    private function enter(KernelBrowser $client, int $id, DossierBuildState $state): void
    {
        $entityManager = $client->getContainer()->get(EntityManagerInterface::class);
        $template = $entityManager->find(Dossier::class, $id) ?? throw new \LogicException('The template.');
        $template->enterBuild($state);
        $entityManager->flush();
    }
}
