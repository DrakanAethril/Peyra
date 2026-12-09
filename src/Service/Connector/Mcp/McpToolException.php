<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

/**
 * A refusal the model should read and act on: returned as a tool result with `isError`, never as a protocol error, so
 * that Claude corrects its call and tries again. The message is French.
 */
final class McpToolException extends \RuntimeException
{
    /** @param list<string> $details one line per problem */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
