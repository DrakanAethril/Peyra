<?php

declare(strict_types=1);

namespace App\Tests\Controller\Library;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Connector\ConnectorAccess;
use App\Service\Connector\ConnectorSetting;
use App\Service\Dossier\Build\Construction\BuildPublication;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\DossierContext;
use App\Tests\Controller\Connector\CallsTheConnector;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The page of a construction « Avec Claude » (step 10.14, conception § 17.6): the corpus `mini` sent by the connector
 * (JSON-RPC, as in step 10.13) is followed on the page of the construction up to « À relire » - a refusal noted there -,
 * and « Revenir avant ce morceau », « Terminer et contrôler », « Publier » and « Abandonner » work from it; the departure
 * « Avec Claude » says the right thing to a teacher the connector is open to and to one it is closed to.
 */
final class BuildPageTest extends WebTestCase
{
    use CallsTheConnector;
    use SignsIn;

    private const string AT = '2026-12-09 10:00';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        // prof.martin is an administrator: the connector is delivered « administrateurs seulement ».
        $this->submitLogin($this->client, 'prof.martin');
        $this->bearer = $this->tokenOf('prof.martin');
    }

    public function testTheMiniCorpusIsFollowedOnItsPageToReviewThenPublished(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);

        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'En construction');
        self::assertSelectorTextContains('main', 'Boulangerie');
        self::assertSelectorTextContains('main table', 'societe');
        self::assertSelectorTextContains('main table', 'Claude, connexion n°');
        self::assertSelectorTextContains('main table', 'Corpus de recette « mini »');
        self::assertSelectorTextContains('main', 'ouverture');

        // Too early to finish: the page says what is missing and writes nothing.
        $this->gesture($page, '/teacher/library/builds/'.$buildId.'/finish', 'form[action$="/finish"] button');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'La construction n’est pas complète');
        self::assertSame('building', $this->build($buildId)->getState()->value);

        // A refusal appears on the page.
        self::assertTrue($this->toolFails('dossier_add', ['buildId' => $buildId, 'document' => $this->json('scenario')]));
        $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main', 'Refus notés');
        self::assertSelectorTextContains('main', 'order.out_of_order');

        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'] as $chunk) {
            $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $this->settle($buildId);
        }
        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main', 'Ce que Peyra a calculé');
        self::assertSelectorTextContains('main', '01/2026');
        self::assertSelectorTextContains('main', '02/2026');
        self::assertSelectorTextContains('main', 'cible 720,00');
        self::assertSelectorTextContains('main', 'Assemblé');
        self::assertSelectorTextContains('main', 'Rapport de vraisemblance');
        self::assertCount(1, $page->filter('form[action$="/finish"]'));
        self::assertCount(0, $page->filter('form[action$="/publish"]'));

        // « Terminer et contrôler » from the page, then the check the scheduler runs.
        $this->gesture($page, '/teacher/library/builds/'.$buildId.'/finish', 'form[action$="/finish"] button');
        self::assertResponseRedirects('/teacher/library/builds/'.$buildId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Contrôle en cours');
        self::assertSelectorExists('[data-live-frame-poll-value="2000"]');
        self::assertTrue($this->client->getContainer()->get(DossierBuildChecking::class)->run($buildId, new \DateTimeImmutable(self::AT)));

        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main', 'À relire');
        self::assertSelectorTextContains('main', 'Contrôle automatique');
        self::assertSelectorTextContains('main', 'Clôture répétée');
        self::assertSelectorExists('[data-live-frame-poll-value="0"]');
        self::assertSelectorExists('form[action$="/recheck"]');

        // « Publier » asks both answers.
        $token = $this->tokenFrom($page, 'form[action$="/publish"] input[name="_token"]');
        $this->client->request('POST', '/teacher/library/builds/'.$buildId.'/publish', ['_token' => $token, 'attest' => ['reviewed']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', BuildPublication::NO_REAL_DATA);
        self::assertSame('to_review', $this->build($buildId)->getState()->value);

        $this->client->request('POST', '/teacher/library/builds/'.$buildId.'/publish', ['_token' => $token, 'attest' => ['reviewed', 'noRealData']]);
        self::assertResponseRedirects('/teacher/library/builds/'.$buildId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Modèle publié');
        self::assertSame('published', $this->build($buildId)->getState()->value);
        self::assertSelectorNotExists('form[action$="/abandon"]');
    }

    /** 15.R: a green check with a pièce missing is not published before its author says so; the gesture on the printing is theirs alone. */
    public function testPublishingWithoutAPieceAsksForItsOwnAnswer(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02', 'missions'] as $chunk) {
            $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $this->settle($buildId);
        }
        $this->stopJanuary($buildId);
        $this->tool('dossier_finish', ['buildId' => $buildId]);
        self::assertTrue($this->client->getContainer()->get(DossierBuildChecking::class)->run($buildId, new \DateTimeImmutable(self::AT)));
        self::assertSame('to_review', $this->build($buildId)->getState()->value);

        $url = '/teacher/library/builds/'.$buildId;
        $without = 'Je publie ce modèle sans 1 pièce non imprimée (MV-26-0004)';
        $page = $this->client->request('GET', $url);
        self::assertSelectorTextContains('main', '1 pièce n’est pas imprimée');
        self::assertSelectorTextContains('.px-checks__item.is-warning', 'Pièces');
        self::assertSelectorTextContains('#build-publish', $without);
        $token = $this->tokenFrom($page, 'form[action$="/publish"] input[name="_token"]');
        $this->client->request('POST', $url.'/publish', ['_token' => $token, 'attest' => ['reviewed', 'noRealData']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'La publication demande l’attestation « '.$without.' », ou leur impression.');

        // The same through the connector.
        $recap = $this->tool('dossier_publish', ['buildId' => $buildId, 'dryRun' => true]);
        self::assertSame(['MV-26-0004'], $recap->strings('unprintedPieces'));
        self::assertSame([BuildPublication::REVIEWED, BuildPublication::NO_REAL_DATA, $without], $recap->strings('attestation'));
        self::assertTrue($this->toolFails('dossier_publish', ['buildId' => $buildId, 'attest' => ['reviewed' => true, 'noRealData' => true]]));
        self::assertSame('to_review', $this->build($buildId)->getState()->value);

        // « Réessayer l'impression » without the page's token does nothing; asked again, the pièce is awaited and still named.
        $this->client->request('POST', $url.'/print', ['_token' => 'autre']);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($this->januaryOf($buildId)->isPrintStopped());
        $this->januaryOf($buildId)->retryPrint(new \DateTimeImmutable(self::AT));
        $this->entityManager()->flush();
        self::assertSame(['MV-26-0004'], $this->tool('dossier_publish', ['buildId' => $buildId, 'dryRun' => true])->strings('unprintedPieces'));

        $this->client->request('POST', $url.'/publish', ['_token' => $token, 'attest' => ['reviewed', 'noRealData', 'withoutPieces']]);
        self::assertResponseRedirects($url);
        self::assertSame('published', $this->build($buildId)->getState()->value);
        self::assertFalse($this->januaryOf($buildId)->isPrinting(), 'Rien ne s’imprime plus dans un modèle publié.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main table', 'Impression arrêtée');
        self::assertSelectorNotExists('form[action$="/print"]');
        self::assertSelectorExists('[data-live-frame-poll-value="0"]');
    }

    public function testBackBeforeAChunkFromThePage(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        foreach (['ouverture', 'scenario'] as $chunk) {
            $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $this->settle($buildId);
        }
        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertCount(0, $page->filter('form[action$="/rewind/1"]'), 'Never before `societe`.');
        self::assertCount(1, $page->filter('form[action$="/rewind/3"]'));

        $this->gesture($page, '/teacher/library/builds/'.$buildId.'/rewind/3', 'form[action$="/rewind/3"] input[name="_token"]');
        self::assertResponseRedirects('/teacher/library/builds/'.$buildId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Retour avant le morceau n° 3');
        self::assertSelectorTextContains('main table', 'Revenu');
        self::assertSelectorTextContains('main', 'scenario');
        self::assertSame('building', $this->build($buildId)->getState()->value);
    }

    public function testAbandonAsksTheTitleTyped(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        $build = $this->build($buildId);
        $templateId = (int) $build->getTemplate()->getId();
        $title = $build->getTemplate()->getLibraryTitle();

        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        $token = $this->tokenFrom($page, 'form[action$="/abandon"] input[name="_token"]');
        $this->client->request('POST', '/teacher/library/builds/'.$buildId.'/abandon', ['_token' => $token, 'title' => 'autre']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Tapez « '.$title.' » exactement');
        self::assertNotNull($this->entityManager()->find(Dossier::class, $templateId));

        $this->client->request('POST', '/teacher/library/builds/'.$buildId.'/abandon', ['_token' => $token, 'title' => $title]);
        self::assertResponseRedirects('/teacher/library');
        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(DossierBuild::class, $buildId));
        self::assertNull($this->entityManager()->find(Dossier::class, $templateId));
    }

    public function testItIsItsAuthorsAlone(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        foreach (['prof.durand', 'lucas.bernard'] as $login) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $this->submitLogin($client, $login);
            $client->request('GET', '/teacher/library/builds/'.$buildId);
            self::assertResponseStatusCodeSame(404, $login);
            $client->request('POST', '/teacher/library/builds/'.$buildId.'/abandon', ['title' => 'x']);
            self::assertResponseStatusCodeSame(404, $login);
            $client->request('POST', '/teacher/library/builds/'.$buildId.'/print');
            self::assertResponseStatusCodeSame(404, $login);
        }
    }

    public function testTheLibraryShowsTheStateAndLeadsToTheConstruction(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        $template = $this->build($buildId)->getTemplate();
        $title = $template->getLibraryTitle();
        $templateId = (int) $template->getId();

        $page = $this->client->request('GET', '/teacher/library?shelf=mine');
        self::assertResponseIsSuccessful();
        $card = $page->filter('.px-templatecard')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), $title))->first();
        self::assertStringContainsString('En construction', $card->text());
        self::assertSame('/teacher/library/builds/'.$buildId, $card->filter('a[href^="/teacher/library/builds/"]')->attr('href'));
        self::assertCount(0, $card->filter('a[href$="/distribute"]'), 'A construction is not distributed.');

        $this->client->request('GET', '/teacher/library/'.$templateId);
        self::assertSelectorTextContains('main', 'Créé avec Claude le');

        // The tools hand out the page's address.
        self::assertStringEndsWith('/teacher/library/builds/'.$buildId, $this->tool('dossier_get', ['buildId' => $buildId])->string('link'));
        self::assertStringEndsWith('/teacher/library/builds/'.$buildId, $this->tool('template_list', ['shelf' => 'building'])->string('rows.0.link'));
    }

    public function testARepeatedPrintFailureIsSaidOnThePageAndByTheTool(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        $chunk = $this->entityManager()->getRepository(DossierBuildChunk::class)->findOneBy(['build' => $this->build($buildId)]) ?? throw new \LogicException('The first chunk.');
        (new \ReflectionProperty($chunk, 'printRequestedAt'))->setValue($chunk, new \DateTimeImmutable(self::AT));
        $chunk->notePrintFailure(new \DateTimeImmutable(self::AT));
        $this->entityManager()->flush();

        $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main table', 'Pièces en cours d’impression');
        self::assertSelectorTextNotContains('main table', 'Impression en échec');

        $this->entityManager()->clear();
        $chunk = $this->entityManager()->find(DossierBuildChunk::class, $chunk->getId()) ?? throw new \LogicException('The chunk.');
        // The empty print pass after the first answer marked the chunk printed: ask again, a second failure on top.
        (new \ReflectionProperty($chunk, 'printRequestedAt'))->setValue($chunk, new \DateTimeImmutable(self::AT));
        $chunk->notePrintFailure(new \DateTimeImmutable(self::AT));
        $chunk->notePrintFailure(new \DateTimeImmutable(self::AT));
        $this->entityManager()->flush();
        $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main table', 'Impression en échec');
        self::assertSelectorTextContains('main table', '2 essais');
        $this->entityManager()->clear();
        $chunk = $this->entityManager()->find(DossierBuildChunk::class, $chunk->getId()) ?? throw new \LogicException('The chunk.');
        (new \ReflectionProperty($chunk, 'printRequestedAt'))->setValue($chunk, new \DateTimeImmutable(self::AT));
        $chunk->notePrintFailure(new \DateTimeImmutable(self::AT));
        $chunk->notePrintFailure(new \DateTimeImmutable(self::AT));
        $this->entityManager()->flush();
        self::assertSame(2, $this->tool('dossier_get', ['buildId' => $buildId])->int('chunks.0.printFailures'));

        $chunk->notePrintProgress();
        self::assertSame(0, $chunk->getPrintFailures());
    }

    /** Once Peyra stopped trying (step 15.2): the page names the pièce and offers the gesture; the page rests. */
    public function testAStoppedPrintingIsNamedAndAskedAgainFromThePage(): void
    {
        $buildId = $this->tool('dossier_create', ['document' => $this->json('societe')])->int('buildId');
        $this->settle($buildId);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01'] as $chunk) {
            $this->tool('dossier_add', ['buildId' => $buildId, 'document' => $this->json($chunk)]);
            $this->settle($buildId);
        }
        $this->stopJanuary($buildId);
        self::assertTrue($this->tool('dossier_get', ['buildId' => $buildId])->bool('chunks.4.printStopped'));

        $page = $this->client->request('GET', '/teacher/library/builds/'.$buildId);
        self::assertSelectorTextContains('main table', 'Impression arrêtée');
        self::assertSelectorTextContains('main table', 'MV-26-0004');
        self::assertSelectorExists('[data-live-frame-poll-value="0"]');
        $this->gesture($page, '/teacher/library/builds/'.$buildId.'/print', 'form[action$="/print"] button');
        self::assertResponseRedirects('/teacher/library/builds/'.$buildId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main table', 'Pièces en cours d’impression');
        self::assertSelectorExists('[data-live-frame-poll-value="2000"]');
    }

    public function testTheDepartureWithClaudeSaysTheRightThingToAnOpenAndToAClosedTeacher(): void
    {
        $page = $this->client->request('GET', '/teacher/library/new');
        self::assertSelectorTextContains('main', 'Avec Claude');
        self::assertSame('/teacher/library/new/claude', $page->filterXPath('//a[contains(@href, "/new/claude")]')->attr('href'));

        // Open (an administrator, the delivery setting): the password first, then the address.
        $this->client->request('GET', '/teacher/library/new/claude');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Choisir le mot de passe du connecteur');
        self::assertSelectorTextContains('#connector-address', 'http://localhost/mcp');
        self::assertSelectorTextContains('main', 'connecteur personnalisé');
        self::assertSelectorExists('main a[href="/teacher/connector"]');
        self::assertSelectorExists('main a[href="/teacher/help/creer-un-dossier-avec-claude"]');
        $this->client->request('GET', '/teacher/help/creer-un-dossier-avec-claude');
        self::assertResponseIsSuccessful();

        // Closed to a teacher who is not an administrator under the delivery setting: said, and no address.
        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->submitLogin($client, 'prof.durand');
        $client->request('GET', '/teacher/library/new/claude');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'n’est pas ouvert à votre compte');
        self::assertStringNotContainsString('/mcp', (string) $client->getResponse()->getContent());
        self::assertSelectorNotExists('#connector-address');

        // Opened to every teacher by the setting: the same teacher gets the way.
        $martin = $client->getContainer()->get(\App\Repository\Identity\UserRepository::class)->findOneBy(['login' => 'prof.martin']);
        $client->getContainer()->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $martin, new \DateTimeImmutable(self::AT));
        $client->getContainer()->get(EntityManagerInterface::class)->flush();
        $client->request('GET', '/teacher/library/new/claude');
        self::assertSelectorTextContains('#connector-address', '/mcp');
    }

    public function testTheAddressOfTheConnectorIsOnItsConnectionsPage(): void
    {
        $this->client->request('GET', '/teacher/connector');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#connector-address', 'http://localhost/mcp');
    }

    // --- helpers

    private function entityManager(): EntityManagerInterface
    {
        return $this->client->getContainer()->get(EntityManagerInterface::class);
    }

    private function build(int $id): DossierBuild
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(DossierBuild::class, $id) ?? throw new \LogicException('No such construction.');
    }

    private function settle(int $buildId): void
    {
        $this->advance($this->build($buildId));
    }

    private function tokenFrom(Crawler $page, string $selector): string
    {
        return (string) $page->filter($selector)->attr('value');
    }

    /** POSTs a gesture of the page with the token its button (or hidden field) carries. */
    private function gesture(Crawler $page, string $url, string $selector): void
    {
        $this->client->request('POST', $url, ['_token' => $this->tokenFrom($page, $selector)]);
    }

    private function januaryOf(int $buildId): DossierBuildChunk
    {
        return $this->entityManager()->getRepository(DossierBuildChunk::class)->findOneBy(['build' => $this->build($buildId), 'rank' => 5]) ?? throw new \LogicException('January’s chunk.');
    }

    /** January's pièce as if Peyra had stopped trying to print it. */
    private function stopJanuary(int $buildId): void
    {
        $chunk = $this->januaryOf($buildId);
        $template = $chunk->getBuild()->getTemplate();
        $this->client->getContainer()->get(DossierContext::class)->within($template, function () use ($template): void {
            foreach ($this->entityManager()->getRepository(Document::class)->findBy(['dossier' => $template]) as $piece) {
                (new \ReflectionProperty($piece, 'entry'))->setValue($piece, null); // as if never printed
            }
            $this->entityManager()->flush();
        });
        $chunk->requestPrintsAgain(new \DateTimeImmutable(self::AT));
        for ($try = 0; $try <= 2 * DossierBuildChunk::PRINT_TRIES; ++$try) {
            $chunk->notePrintFailure(new \DateTimeImmutable(self::AT)->modify('+'.(5 * $try).' minutes'));
        }
        $this->entityManager()->flush();
    }
}
