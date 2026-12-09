<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** The tools of the connector, by name. Every teacher the connector is open to is given all of them. */
final readonly class McpToolRegistry
{
    /** @var list<McpTool> */
    private array $tools;

    /** @param iterable<McpTool> $tools */
    public function __construct(#[AutowireIterator(McpTool::TAG)] iterable $tools)
    {
        $list = [];
        foreach ($tools as $tool) {
            $list[] = $tool;
        }
        usort($list, static fn (McpTool $a, McpTool $b): int => strcmp($a->name(), $b->name()));
        $this->tools = $list;
    }

    /** @return list<McpTool> */
    public function all(): array
    {
        return $this->tools;
    }

    public function find(string $name): ?McpTool
    {
        foreach ($this->tools as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }
}
