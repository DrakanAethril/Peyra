<?php

declare(strict_types=1);

namespace App\Tests\Controller\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Identity\User;
use App\Repository\Identity\UserRepository;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\OAuth\Pkce;
use App\Service\Connector\OAuth\TokenIssuer;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Tests\Support\JsonTree;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Calling the connector's MCP endpoint over HTTP as claude.ai does: a connection of a teacher (the grant and token issuer
 * of the OAuth flow), JSON-RPC messages, a tool's structured answer or its refusal - every block under 30 Ko.
 */
trait CallsTheConnector
{
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private KernelBrowser $client;
    private string $bearer = '';
    private int $id = 0;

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
