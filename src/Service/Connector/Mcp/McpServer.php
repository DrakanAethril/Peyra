<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Service\Shared\JsonRequestPayload;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The Model Context Protocol, the part of it this server speaks (recopied from Formatool): JSON-RPC 2.0 over plain
 * HTTP POST, one message per request, a JSON answer, **no session and no stream** - a held stream would pin a worker
 * for as long as a conversation lasts, and every request carries its own OAuth token.
 *
 * Methods: `initialize`, `ping`, `tools/list`, `tools/call`, `prompts/list`, `prompts/get`, and the client's
 * notifications, which need no answer.
 */
final class McpServer
{
    /** Newest first: the first one the client also speaks is the one answered. */
    public const array PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;

    /** @var list<McpPrompt> */
    private readonly array $prompts;

    /** @param iterable<McpPrompt> $prompts */
    public function __construct(
        private readonly McpToolRegistry $tools,
        #[AutowireIterator(McpPrompt::TAG)] iterable $prompts,
        private readonly LoggerInterface $logger,
    ) {
        $list = [];
        foreach ($prompts as $prompt) {
            $list[] = $prompt;
        }
        $this->prompts = $list;
    }

    /**
     * @param array<array-key, mixed> $message one decoded JSON-RPC message
     *
     * @return array<string, mixed>|null the response, or null for a notification
     */
    public function handle(array $message, User $user, ?OAuthGrant $grant, \DateTimeImmutable $now): ?array
    {
        $payload = JsonRequestPayload::fromArray($message);
        $id = $message['id'] ?? null;
        $method = $payload->string('method');

        if ('2.0' !== $payload->string('jsonrpc') || '' === $method) {
            return self::error(\is_int($id) || \is_string($id) ? $id : null, self::INVALID_REQUEST, 'Invalid JSON-RPC 2.0 request.');
        }
        // A notification has no id and gets no answer - `notifications/initialized` above all.
        if (!\array_key_exists('id', $message)) {
            return null;
        }
        if (!\is_int($id) && !\is_string($id)) {
            return self::error(null, self::INVALID_REQUEST, 'The request id must be a string or an integer.');
        }

        $params = $payload->object('params');

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping' => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => array_map($this->describeTool(...), $this->tools->all())]),
            'tools/call' => $this->callTool($id, $params, $user, $grant, $now),
            'prompts/list' => self::result($id, ['prompts' => array_map($this->describePrompt(...), $this->prompts)]),
            'prompts/get' => $this->getPrompt($id, $params),
            default => self::error($id, self::METHOD_NOT_FOUND, \sprintf('Method not found: %s', $method)),
        };
    }

    /** @return array{jsonrpc: string, id: int|string|null, error: array{code: int, message: string}} */
    public static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @param array<string, mixed>|\stdClass $result
     *
     * @return array{jsonrpc: string, id: int|string, result: array<string, mixed>|\stdClass}
     */
    private static function result(int|string $id, array|\stdClass $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function initialize(JsonRequestPayload $params): array
    {
        $asked = $params->string('protocolVersion');

        return [
            'protocolVersion' => \in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => ['name' => 'peyra', 'title' => 'Peyra', 'version' => '1.0.0'],
            'instructions' => McpInstructions::text(),
        ];
    }

    /** @return array<string, mixed> */
    private function describeTool(McpTool $tool): array
    {
        return [
            'name' => $tool->name(),
            'title' => $tool->title(),
            'description' => $tool->description(),
            'inputSchema' => $tool->inputSchema(),
            'annotations' => [
                'title' => $tool->title(),
                'readOnlyHint' => $tool->isReadOnly(),
                // Only a return before a chunk takes installed work out of a template; nothing deletes a template, a
                // construction, a distribution or a mission (conception § 17.7.2).
                'destructiveHint' => $tool instanceof McpDestructiveTool,
                'idempotentHint' => $tool->isReadOnly(),
                'openWorldHint' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function describePrompt(McpPrompt $prompt): array
    {
        return [
            'name' => $prompt->name(),
            'title' => $prompt->title(),
            'description' => $prompt->description(),
            'arguments' => $prompt->arguments(),
        ];
    }

    /** @return array<string, mixed> */
    private function callTool(int|string $id, JsonRequestPayload $params, User $user, ?OAuthGrant $grant, \DateTimeImmutable $now): array
    {
        $name = $params->string('name');
        $tool = $this->tools->find($name);
        if (null === $tool) {
            return self::error($id, self::INVALID_PARAMS, \sprintf('Unknown tool: %s', $name));
        }

        try {
            $result = $tool->call(new McpToolCall($user, $grant, $params->object('arguments'), $now));
        } catch (McpToolException $exception) {
            $result = McpToolResult::error($exception);
        } catch (\Throwable $exception) {
            // The model is told something went wrong, never what: a message can carry a query or somebody's data.
            $this->logger->error('Claude connector tool failed', ['tool' => $name, 'exception' => $exception]);
            $result = McpToolResult::error(new McpToolException('L’opération n’a pas abouti à cause d’une erreur interne de Peyra. Vérifiez dans Peyra ce qui a été enregistré avant de réessayer.'));
        }

        return self::result($id, $result->toArray());
    }

    /** @return array<string, mixed> */
    private function getPrompt(int|string $id, JsonRequestPayload $params): array
    {
        $name = $params->string('name');
        foreach ($this->prompts as $prompt) {
            if ($prompt->name() !== $name) {
                continue;
            }
            $arguments = [];
            foreach ($params->object('arguments')->toArray() as $key => $value) {
                if (\is_string($key) && \is_scalar($value)) {
                    $arguments[$key] = trim((string) $value);
                }
            }

            return self::result($id, [
                'description' => $prompt->description(),
                'messages' => [[
                    'role' => 'user',
                    'content' => ['type' => 'text', 'text' => $prompt->render($arguments)],
                ]],
            ]);
        }

        return self::error($id, self::INVALID_PARAMS, \sprintf('Unknown prompt: %s', $name));
    }
}
