<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Identity\User;
use App\Service\Shared\JsonRequestPayload;

/** One call of a tool: who, through which connection, with what, and when (the server's clock, read by the controller). */
final readonly class McpToolCall
{
    public function __construct(
        public User $user,
        public ?OAuthGrant $grant,
        public JsonRequestPayload $arguments,
        public \DateTimeImmutable $now,
    ) {
    }

    /** @throws McpToolException */
    public function requiredId(string $key): int
    {
        $id = $this->arguments->int($key);
        if (null === $id || $id <= 0) {
            throw new McpToolException(\sprintf('L’argument « %s » est obligatoire (identifiant numérique).', $key));
        }

        return $id;
    }

    /** @throws McpToolException */
    public function requiredString(string $key): string
    {
        $value = trim($this->arguments->string($key));
        if ('' === $value) {
            throw new McpToolException(\sprintf('L’argument « %s » est obligatoire.', $key));
        }

        return $value;
    }

    /**
     * A day written « 2026-01-31 », or null when the argument is absent.
     *
     * @throws McpToolException
     */
    public function optionalDate(string $key): ?\DateTimeImmutable
    {
        $typed = trim($this->arguments->string($key));
        if ('' === $typed) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);
        if (false === $day || $day->format('Y-m-d') !== $typed) {
            throw new McpToolException(\sprintf('L’argument « %s » est une date « AAAA-MM-JJ » (reçu « %s »).', $key, $typed));
        }

        return $day;
    }

    /** @throws McpToolException */
    public function requiredDate(string $key): \DateTimeImmutable
    {
        return $this->optionalDate($key) ?? throw new McpToolException(\sprintf('L’argument « %s » est obligatoire : une date « AAAA-MM-JJ ».', $key));
    }

    /** The page asked (1 by default), for the lists that are cut. */
    public function page(): int
    {
        return max(1, $this->arguments->int('page') ?? 1);
    }
}
