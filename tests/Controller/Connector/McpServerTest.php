<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorAccess;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Repository\Identity\UserRepository;
use App\Security\SignIn;
use App\Service\Connector\ConnectorSetting;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\OAuth\Pkce;
use App\Service\Connector\OAuth\TokenIssuer;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Format\CatalogPart;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Tests\Support\JsonTree;
use App\Tests\Support\SignsIn;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The connector's MCP endpoint over HTTP (step 10.12, conception § 17.7): the 401 and its WWW-Authenticate, the protocol
 * (`initialize`, `tools/list`, `tools/call`, the prompt), every tool of reading on a construction `mini` built through the
 * same door as the connector will use, the answers under 30 Ko, the rights (a construction is its author's alone), the
 * setting and the entry rule asked again at each call, and no student's name in any answer.
 */
final class McpServerTest extends WebTestCase
{
    use SignsIn;

    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const string AT = '2026-12-09 10:00';

    private KernelBrowser $client;
    private string $bearer = '';
    private int $id = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = $this->client->getContainer();
        $martin = $container->get(SignIn::class)->withoutPassword('prof.martin', null);
        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $martin, new \DateTimeImmutable(self::AT));
        $container->get(EntityManagerInterface::class)->flush();
        $this->bearer = $this->tokenOf('prof.martin');
    }

    public function testWithoutATokenTheAnswerIsA401ThatPointsAtTheMetadata(): void
    {
        $this->client->request('POST', '/mcp', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $this->client->request('POST', '/mcp', [], [], ['HTTP_AUTHORIZATION' => 'Bearer pyat_nope.nope', 'CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testASessionOfPeyraIsNotAToken(): void
    {
        $this->submitLogin($this->client, 'prof.martin');
        self::assertResponseRedirects();
        $this->client->request('POST', '/mcp', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheProtocolInitializePingNotificationsAndTheStreamRefusal(): void
    {
        $result = $this->rpc('initialize', ['protocolVersion' => '2025-06-18'])->tree('result');
        self::assertSame('2025-06-18', $result->string('protocolVersion'));
        self::assertSame('peyra', $result->string('serverInfo.name'));
        self::assertStringContainsString('Règle d’or : tu inventes les faits, Peyra calcule le reste.', $result->string('instructions'));
        self::assertStringContainsString('`format_guide`', $result->string('instructions'));

        self::assertSame('2025-11-25', $this->rpc('initialize', ['protocolVersion' => '1999-01-01'])->string('result.protocolVersion'));
        self::assertSame(0, $this->rpc('ping')->count('result'));
        self::assertSame(-32601, $this->rpc('nothing/here')->int('error.code'));

        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        self::assertResponseStatusCodeSame(202);

        $this->client->request('POST', '/mcp', [], [], $this->headers(), '[{"jsonrpc":"2.0"}]');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/mcp', [], [], $this->headers(), '{not json');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/mcp', [], [], $this->headers());
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/mcp', [], [], $this->headers() + ['HTTP_ORIGIN' => 'https://evil.example'], '{}');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheListOfToolsAndThePrompt(): void
    {
        $tools = $this->rpc('tools/list')->list('result.tools');
        self::assertSame(['dossier_get', 'format_guide', 'reference_get', 'template_list', 'whoami'], array_map(static fn (JsonTree $tool): string => $tool->string('name'), $tools));
        foreach ($tools as $tool) {
            self::assertSame('object', $tool->string('inputSchema.type'));
            self::assertTrue($tool->bool('annotations.readOnlyHint'), $tool->string('name'));
            self::assertFalse($tool->bool('annotations.destructiveHint'));
        }

        self::assertSame('creer_dossier', $this->rpc('prompts/list')->string('result.prompts.0.name'));
        $prompt = $this->rpc('prompts/get', ['name' => 'creer_dossier', 'arguments' => ['secteur' => 'boulangerie']]);
        self::assertStringContainsString('- secteur : boulangerie', $prompt->string('result.messages.0.content.text'));
        self::assertSame(-32602, $this->rpc('prompts/get', ['name' => 'nothing'])->int('error.code'));
        self::assertSame(-32602, $this->rpc('tools/call', ['name' => 'nothing'])->int('error.code'));
    }

    public function testWhoamiAndTemplateListFollowTheTeachersConstructions(): void
    {
        $empty = $this->tool('whoami');
        self::assertSame('Jean-Pierre Martin', $empty->string('teacher.displayName'));
        self::assertSame(3, $empty->int('quotas.buildingConstructions.limit'));
        self::assertSame(0, $empty->int('quotas.buildingConstructions.used'));
        self::assertSame(0, $empty->count('constructions'));

        $build = $this->mini();
        $whoami = $this->tool('whoami');
        self::assertSame(1, $whoami->int('quotas.buildingConstructions.used'));
        self::assertSame($build->getId(), $whoami->int('constructions.0.buildId'));
        self::assertSame('building', $whoami->string('constructions.0.state'));

        $building = $this->tool('template_list', ['shelf' => 'building']);
        self::assertSame(1, $building->int('total'));
        self::assertSame($build->getTemplate()->getId(), $building->int('rows.0.templateId'));
        self::assertSame('building', $building->string('rows.0.buildState'));
        self::assertStringStartsWith('http://localhost/teacher/library/', $building->string('rows.0.link'));
        self::assertSame($build->getId(), $this->tool('template_list')->int('rows.0.buildId'));
        self::assertSame(0, $this->tool('template_list', ['shelf' => 'shared'])->int('total'));
        self::assertTrue($this->toolFails('template_list', ['shelf' => 'nowhere']));
    }

    public function testDossierGetReadsWhatPeyraComputed(): void
    {
        $build = $this->mini();
        $id = (int) $build->getId();

        $summary = $this->tool('dossier_get', ['buildId' => $id]);
        self::assertSame('Boulangerie Lumen SARL', $summary->string('company'));
        self::assertSame('building', $summary->string('state'));
        self::assertSame(['societe', 'ouverture', 'scenario', 'paie', 'operations', 'operations', 'paie'], $summary->column('chunks', 'kind'));
        self::assertSame(['2026-01', '2026-02'], $summary->strings('monthsAssembled'));
        self::assertSame('missions', $summary->string('awaited.0.chunk'));
        self::assertStringContainsString('dossier_finish', $summary->string('awaited.0.text'));
        self::assertTrue($summary->isNull('installing'));

        $month = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'month', 'month' => '2026-01']);
        self::assertTrue($month->bool('assembled'));
        self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $month->string('revenue'));
        self::assertGreaterThan(0, $month->count('cashAtMonthEnd'));
        self::assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', $month->string('vat.collected'));
        self::assertTrue($this->toolFails('dossier_get', ['buildId' => $id, 'view' => 'month']));

        $balance = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'balance', 'date' => '2026-01-31']);
        self::assertContains('512', $balance->column('roots', 'root'));
        $bank = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'balance', 'date' => '2026-01-31', 'account' => '512']);
        self::assertGreaterThan(0, $bank->count('rows'));
        foreach ($bank->column('rows', 'account') as $account) {
            self::assertStringStartsWith('512', $account);
        }

        $third = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'third_parties', 'date' => '2026-02-28']);
        self::assertGreaterThan(0, $third->count('thirdParties.rows'));

        $employees = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'employees']);
        self::assertSame('S001', $employees->string('rows.0.number'));
        $payslip = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'payslip', 'number' => 'S001', 'month' => '2026-01']);
        self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $payslip->string('gross'));
        self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $payslip->string('netPay'));
        self::assertTrue($this->toolFails('dossier_get', ['buildId' => $id, 'view' => 'payslip', 'number' => 'S999', 'month' => '2026-01']));

        $report = $this->tool('dossier_get', ['buildId' => $id, 'view' => 'report']);
        self::assertTrue($report->has('report.signals'));
        self::assertTrue($report->has('report.names'));
        self::assertSame('building', $this->tool('dossier_get', ['buildId' => $id, 'view' => 'check'])->string('state'));
        self::assertSame(0, $this->tool('dossier_get', ['buildId' => $id, 'view' => 'missions'])->count('missions'));
        self::assertTrue($this->toolFails('dossier_get', ['buildId' => $id, 'view' => 'unknown']));
    }

    public function testAConstructionIsItsAuthorsAlone(): void
    {
        $build = $this->mini();
        $this->client->getContainer()->get(SignIn::class)->withoutPassword('prof.durand', null);
        $this->bearer = $this->tokenOf('prof.durand');

        self::assertTrue($this->toolFails('dossier_get', ['buildId' => (int) $build->getId()]));
        self::assertSame(0, $this->tool('template_list', ['shelf' => 'building'])->int('total'));
        self::assertSame(0, $this->tool('whoami')->int('quotas.buildingConstructions.used'));
    }

    public function testReferencesAreReadByTheScreensOwnReaders(): void
    {
        $chart = $this->tool('reference_get', ['what' => 'chart', 'date' => '2026-01-01', 'filter' => '411']);
        self::assertGreaterThan(0, $chart->count('rows'));
        self::assertSame('411', substr($chart->string('rows.0.account'), 0, 3));
        self::assertSame(6, \strlen($chart->string('rows.0.account')));

        self::assertGreaterThan(0, $this->tool('reference_get', ['what' => 'vat_rates', 'date' => '2026-02-14'])->count('rates'));
        self::assertGreaterThan(0, $this->tool('reference_get', ['what' => 'regulatory', 'date' => '2026-02-14', 'filter' => 'smic'])->count('rows'));
        $agreements = $this->tool('reference_get', ['what' => 'agreements']);
        self::assertGreaterThan(0, $agreements->count('agreements'));
        $levels = $this->tool('reference_get', ['what' => 'agreement_levels', 'date' => '2026-02-14', 'filter' => $agreements->string('agreements.0.idcc')]);
        self::assertGreaterThan(0, $levels->count('levels'));
        self::assertGreaterThan(0, $this->tool('reference_get', ['what' => 'payroll_items'])->count('items'));
        $activities = $this->tool('reference_get', ['what' => 'referential', 'filter' => 'P1']);
        self::assertGreaterThan(0, $activities->count('activities'));
        self::assertSame('P1', $activities->string('activities.0.process'));
        self::assertContains('payroll', $this->tool('reference_get', ['what' => 'modules'])->column('modules', 'code'));
        $fiction = $this->tool('reference_get', ['what' => 'fiction_rules']);
        self::assertStringContainsString('999', $fiction->string('siren'));
        self::assertStringContainsString('01 99 00', $fiction->string('phone'));

        // A dated list without its date, and a list that does not exist, are refusals the model reads.
        self::assertTrue($this->toolFails('reference_get', ['what' => 'chart']));
        self::assertTrue($this->toolFails('reference_get', ['what' => 'vat_rates', 'date' => '14/02/2026']));
        self::assertTrue($this->toolFails('reference_get', ['what' => 'nothing']));
    }

    public function testEveryPartOfTheCatalogueIsServedUnderTheLimit(): void
    {
        foreach (CatalogPart::cases() as $part) {
            self::assertLessThanOrEqual(McpToolResult::LIMIT, \strlen($this->text($this->call('format_guide', ['part' => $part->value]))), $part->value);
        }
        $all = $this->text($this->call('format_guide', ['part' => 'all']));
        self::assertLessThanOrEqual(McpToolResult::LIMIT, \strlen($all));
        self::assertStringContainsString('`operation_kinds`', $all);
        self::assertTrue($this->toolFails('format_guide', ['part' => 'nothing']));
    }

    public function testTheConnectorClosedOrTheEntryRuleWithdrawnStopsTheConnectionWithoutRevokingIt(): void
    {
        self::assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode());
        $container = $this->client->getContainer();
        $martin = $this->user('prof.martin');

        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Closed, $martin, new \DateTimeImmutable(self::AT));
        $container->get(EntityManagerInterface::class)->flush();
        self::assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode());

        $container->get(ConnectorSetting::class)->change(ConnectorAccess::Teachers, $this->user('prof.martin'), new \DateTimeImmutable(self::AT));
        $container->get(EntityManagerInterface::class)->flush();
        self::assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode(), 'Le connecteur rouvert, la même connexion sert de nouveau.');

        $this->user('prof.martin')->refreshFromDirectory('prof.martin', 'Jean-Pierre Martin', null, [], $martin->getKind(), $martin->getEntryBasis());
        $container->get(EntityManagerInterface::class)->flush();
        self::assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode(), 'Un enseignant que la règle d’entrée ne laisse plus entrer perd le connecteur au prochain appel.');
        $grant = $container->get(EntityManagerInterface::class)->getRepository(OAuthGrant::class)->findOneBy([]);
        self::assertFalse($grant?->isRevoked());
    }

    public function testAnAnswerLongerThanTheLimitIsARefusalThatSaysHowToAskForLess(): void
    {
        $this->expectException(McpToolException::class);
        McpToolResult::text(str_repeat('é', McpToolResult::LIMIT));
    }

    public function testNoToolAnswersWithAStudentsName(): void
    {
        $container = $this->client->getContainer();
        $names = [];
        foreach (['lucas.bernard', 'manon.chevalier', 'ines.morel'] as $login) {
            $container->get(SignIn::class)->withoutPassword($login, null);
            $student = $this->user($login);
            $names[] = $student->getDisplayName();
            $names[] = $student->getLogin();
        }
        $build = $this->mini();
        $id = (int) $build->getId();
        $answers = [$this->text($this->call('whoami'))];
        foreach (['mine', 'building', 'shared', 'common'] as $shelf) {
            $answers[] = $this->text($this->call('template_list', ['shelf' => $shelf]));
        }
        foreach (['summary', 'month', 'balance', 'third_parties', 'employees', 'missions', 'report', 'check'] as $view) {
            $answers[] = $this->text($this->call('dossier_get', ['buildId' => $id, 'view' => $view, 'month' => '2026-02']));
        }
        $answers[] = $this->text($this->call('dossier_get', ['buildId' => $id, 'view' => 'payslip', 'number' => 'S001', 'month' => '2026-02']));
        foreach (['chart', 'vat_rates', 'regulatory', 'agreements', 'payroll_items', 'referential', 'modules', 'fiction_rules'] as $what) {
            $answers[] = $this->text($this->call('reference_get', ['what' => $what, 'date' => '2026-02-14']));
        }
        $answers[] = $this->text($this->call('format_guide', ['part' => 'classes']));
        $answers[] = $this->rpc('prompts/get', ['name' => 'creer_dossier'])->string('result.messages.0.content.text');
        $answers[] = $this->rpc('initialize')->string('result.instructions');
        $everything = implode("\n", $answers);
        self::assertGreaterThan(10000, \strlen($everything));
        foreach ($names as $name) {
            self::assertStringNotContainsString($name, $everything);
        }
    }

    // --- helpers

    private function user(string $login): User
    {
        return $this->client->getContainer()->get(UserRepository::class)->findOneBy(['login' => $login]) ?? throw new \LogicException('No such account.');
    }

    /** A connection of that teacher, through the grant and token issuer the OAuth flow uses; returns its access token. */
    private function tokenOf(string $login): string
    {
        $container = $this->client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable();
        $registered = new OAuthClient('client-'.$login, 'Claude', [self::REDIRECT], null, $now);
        $grant = new OAuthGrant($this->user($login), $registered, 'dossiers', $now);
        $entityManager->persist($registered);
        $entityManager->persist($grant);
        $entityManager->flush();
        $issuer = $container->get(TokenIssuer::class);
        $code = $issuer->issueCode($grant, self::REDIRECT, Pkce::challengeOf(self::VERIFIER), null, $now);

        return $issuer->exchangeCode($registered, $code, self::REDIRECT, self::VERIFIER, null, $now)->accessToken;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$this->bearer, 'CONTENT_TYPE' => 'application/json'];
    }

    /** @param array<string, mixed> $message */
    private function post(array $message): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request('POST', '/mcp', [], [], $this->headers(), json_encode($message, \JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    /** @param array<string, mixed> $params */
    private function rpc(string $method, array $params = []): JsonTree
    {
        $response = $this->post(['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => $method, 'params' => $params]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = JsonTree::decode((string) $response->getContent());
        self::assertSame($this->id, $body->int('id'));

        return $body;
    }

    /**
     * A tool's result, every block of it under the limit.
     *
     * @param array<string, mixed> $arguments
     */
    private function call(string $tool, array $arguments = []): JsonTree
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments])->tree('result');
        foreach ($result->column('content', 'text') as $text) {
            self::assertLessThanOrEqual(McpToolResult::LIMIT, \strlen($text), $tool.' passe 30 Ko');
        }

        return $result;
    }

    /**
     * The structured answer of a tool that succeeded.
     *
     * @param array<string, mixed> $arguments
     */
    private function tool(string $tool, array $arguments = []): JsonTree
    {
        $result = $this->call($tool, $arguments);
        self::assertFalse($result->bool('isError'), $this->text($result));

        return $result->tree('structuredContent');
    }

    /** @param array<string, mixed> $arguments */
    private function toolFails(string $tool, array $arguments): bool
    {
        return $this->call($tool, $arguments)->bool('isError');
    }

    private function text(JsonTree $result): string
    {
        return implode("\n", $result->column('content', 'text'));
    }

    /** `mini` installed through DossierBuilds, as the connector's writing tools will do (step 10.13): author prof.martin. */
    private function mini(): DossierBuild
    {
        $container = $this->client->getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $builds = $container->get(DossierBuilds::class);
        $now = new \DateTimeImmutable(self::AT);
        $author = $this->user('prof.martin');
        $build = $builds->create($author, $this->json('societe'), null, $now);
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $added = $builds->add($this->user('prof.martin'), $entityManager->find(DossierBuild::class, $build->getId()) ?? $build, $this->json($chunk), null, $now);
            self::assertInstanceOf(DossierBuildChunk::class, $added, $added instanceof BuildRefusal ? $added->path.' : '.$added->message : '');
            $this->advance($build);
            $installed = $entityManager->find(DossierBuildChunk::class, $added->getId());
            self::assertSame(DossierBuildChunkState::Installed, $installed?->getState(), (string) $installed?->getFailure());
        }

        return $entityManager->find(DossierBuild::class, $build->getId()) ?? $build;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = $this->client->getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function json(string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/Build/mini/'.$chunk.'.json');
    }
}
