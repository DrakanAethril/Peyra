<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpMissions;

/**
 * `mission_list` (conception § 17.13.1, step 10.16a): the teacher's missions, as Bibliothèque › Missions lists them, each
 * with the state of its answer key and where it is given. No name.
 */
final readonly class MissionListTool implements McpTool
{
    public function __construct(private McpMissions $missions)
    {
    }

    public function name(): string
    {
        return 'mission_list';
    }

    public function title(): string
    {
        return 'Les missions de l’enseignant';
    }

    public function description(): string
    {
        return 'Liste les missions de l’enseignant (`missionId`, titre, modèle) ; `templateId` restreint à celles d’un modèle. Chacune dit l’état de son corrigé (`playing` : Peyra le joue, `failed` : son jeu a été refusé, `none` : aucun, `in_progress` : commencé, `to_review` : enregistré par Peyra, à relire par l’enseignant, `reviewed` : enregistré et relu), si elle a été construite au format (`built`) et les distributions où elle est donnée. Le détail se lit par `mission_get`.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'templateId' => ['type' => 'integer', 'description' => 'Facultatif : les missions de ce modèle seulement.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        return McpToolResult::data($this->missions->list($call->user, $call->arguments->int('templateId')));
    }
}
