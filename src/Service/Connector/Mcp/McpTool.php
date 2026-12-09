<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One tool of the Claude connector - one thing Claude may do on Peyra in its teacher's name (recopied from Formatool,
 * without its feature gate: Peyra has one setting for the whole connector, ConnectorSetting).
 *
 * A tool is a thin door onto the services the screens already use: it reads its arguments, asks the same voters and
 * calls the same doors (conception § 17.7.1). The texts (title, description, schema descriptions) are French: they are
 * read by the model that talks to a French-speaking teacher.
 */
#[AutoconfigureTag(self::TAG)]
interface McpTool
{
    public const string TAG = 'peyra.mcp_tool';

    /** snake_case, stable: a conversation under way calls it by that name. */
    public function name(): string;

    public function title(): string;

    public function description(): string;

    /**
     * The JSON Schema of the arguments (`type: object`).
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /** True only when the tool writes nothing: claude.ai asks before running one that writes. */
    public function isReadOnly(): bool;

    /**
     * @throws McpToolException for anything the model should read and correct
     */
    public function call(McpToolCall $call): McpToolResult;
}
