<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Connector\ConnectorQuota;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpMissionCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Connector\Mcp\Reading\McpMissions;
use App\Service\Mission\AnswerKey\BuiltMissions;
use App\Service\Mission\MissionRefused;

/**
 * `mission_update` (conception § 17.13.2, step 10.16b): a mission written in the format replaced whole while it was never
 * given - what its last play generated taken back, its answer key played again and its review lost; refused after, the
 * screen keeps the hand. With `dryRun`, the check and nothing written. Counted in the class quota.
 */
final readonly class MissionUpdateTool implements McpTool
{
    public function __construct(
        private McpMissions $reading,
        private McpMissionCalls $calls,
        private BuiltMissions $missions,
        private McpQuotas $quotas,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'mission_update';
    }

    public function title(): string
    {
        return 'Remplacer une mission';
    }

    public function description(): string
    {
        return 'Remplace entière une mission que tu as écrite au format (`missionId`, `mission_list`) tant qu’elle n’a jamais été donnée : `document` est la mission complète, de la même forme que pour `mission_create`. Ce que son dernier jeu avait écrit est retiré (ses pièces générées dans le modèle, son corrigé), puis son corrigé est rejoué en arrière-plan : l’enseignant le relit de nouveau avant le don. Refusée pour une mission écrite à l’écran ou déjà donnée : l’écran garde la main. Un refus de vérification nomme le premier défaut ; rien n’est écrit. `dryRun: true` : la vérification seule. Compté dans le quota des écritures sur les classes.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['missionId', 'document'],
            'properties' => [
                'missionId' => ['type' => 'integer', 'description' => 'La mission, lue par `mission_list`.'],
                'document' => ['type' => ['object', 'string'], 'description' => 'La mission entière, au format de `format_guide` (partie « Missions »).'],
                'dryRun' => ['type' => 'boolean', 'description' => 'Vrai : vérifier seulement, rien n’est écrit.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $mission = $this->reading->mission($call->requiredId('missionId'));
        $template = $mission->getTemplate() ?? throw new McpToolException('Le dossier modèle de cette mission a été supprimé.');
        $refusal = $this->missions->updateRefusal($mission);
        if (null !== $refusal) {
            throw McpToolException::withData($refusal, ['refused' => ['code' => 'mission.update', 'message' => $refusal], 'link' => $this->links->mission($mission), 'written' => 'rien']);
        }
        $document = McpMissionCalls::document($call);
        $this->calls->mayWritePieces($template, $document, $mission);
        if ($call->arguments->bool('dryRun')) {
            $trial = $this->missions->trial($template, $document, $mission);
            if (!$trial->isAccepted()) {
                throw McpBuildCalls::refused($trial->refusal ?? throw new \LogicException('A refused mission says why.'));
            }

            return McpToolResult::data([
                'accepted' => true,
                'mission' => McpMissionCalls::summary($trial),
                'then' => 'La mission passe : rappelle sans `dryRun` pour la remplacer (son corrigé sera rejoué et relu de nouveau).',
                'written' => 'rien',
            ]);
        }
        $this->quotas->take($call->user, ConnectorQuota::ClassWrite, $call->now);
        $missionId = (int) $mission->getId();
        $link = $this->links->reviewTab($mission);
        try {
            $refused = $this->missions->update($mission, $document, $call->user, McpMissionCalls::origin($call), $call->now);
        } catch (MissionRefused $refusedByDoor) {
            throw McpMissionCalls::refusedBy($refusedByDoor);
        }
        if (null !== $refused) {
            throw McpBuildCalls::refused($refused);
        }

        return McpToolResult::data([
            'missionId' => $missionId,
            'state' => 'playing',
            'link' => $link,
            'then' => 'La mission est remplacée ; Peyra rejoue son corrigé en arrière-plan. Relis `mission_get` (`to_review` ou `failed`), puis donne le lien à l’enseignant pour qu’il relise le corrigé.',
        ]);
    }
}
