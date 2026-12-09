<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

/**
 * A refusal the model should read and act on: returned as a tool result with `isError`, never as a protocol error, so
 * that Claude corrects its call and tries again. The message is French. A refusal that carries an object - a chunk's
 * refusal (conception § 17.4.3), a quota with its `retryAfterSeconds` (§ 17.7.7) - is answered as that JSON object.
 */
final class McpToolException extends \RuntimeException
{
    /**
     * @param list<string>              $details one line per problem
     * @param array<string, mixed>|null $data    the object answered instead of the message
     */
    public function __construct(string $message, public readonly array $details = [], public readonly ?array $data = null)
    {
        parent::__construct($message);
    }

    /** @param array<string, mixed> $data */
    public static function withData(string $message, array $data): self
    {
        return new self($message, [], $data);
    }
}
