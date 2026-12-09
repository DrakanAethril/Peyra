<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpFit;
use App\Service\Connector\Mcp\Reading\McpMissions;

/**
 * `mission_get` (conception § 17.13.1, step 10.16a): one of the teacher's missions - its sheet, its document when it was
 * built in `peyra-dossier/1`, its answer key as the Corrigé tab shows it, where it is given. No name.
 */
final readonly class MissionGetTool implements McpTool
{
    public function __construct(private McpMissions $missions)
    {
    }

    public function name(): string
    {
        return 'mission_get';
    }

    public function title(): string
    {
        return 'Une mission';
    }

    public function description(): string
    {
        return 'Lit une mission de l’enseignant (`missionId`, `mission_list`) : son énoncé, ses tâches, ses réglages (`mission`), son document au format `peyra-dossier/1` si elle a été construite (`document`, avec `setup` et `answer`), son corrigé (`answerKey` : chaque pièce et l’écriture attendue, les tolérances) et les distributions où elle est donnée.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['missionId'],
            'properties' => [
                'missionId' => ['type' => 'integer', 'description' => 'La mission, lue par `mission_list`.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $data = $this->missions->get($this->missions->mission($call->requiredId('missionId')));

        return McpToolResult::data(McpFit::cut($data, 'answerKey', ['pieces', 'otherEntries'], 'le reste se lit sur l’onglet Corrigé de la mission (`link`)'));
    }
}
