<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Connector\ConnectorQuota;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpMissionCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Mission\AnswerKey\BuiltMissions;
use App\Service\Mission\MissionRefused;

/**
 * `mission_create` (conception § 17.13.2, step 10.16b): a mission written in `peyra-dossier/1` on a published template of
 * the teacher's library, checked whole first (BuiltMissions::trial(), family 7 of the validator); with `dryRun`, that
 * check and nothing written. Its answer key is played in the background from its gestures and waits for the teacher's
 * review in Peyra before the mission can be given. Counted in the class quota.
 */
final readonly class MissionCreateTool implements McpTool
{
    public function __construct(
        private McpMissionCalls $calls,
        private BuiltMissions $missions,
        private McpQuotas $quotas,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'mission_create';
    }

    public function title(): string
    {
        return 'Créer une mission sur un modèle';
    }

    public function description(): string
    {
        return 'Crée une mission sur un modèle publié de l’enseignant (`templateId`, `template_list`) : `document` est UNE mission, de la forme de `format_guide` (partie « Missions », la même que dans un morceau `missions`, hors d’une construction), avec ses pièces, ses erreurs glissées, `setup` et `answer`. Peyra la vérifie contre le modèle tel qu’il est (sa date, ses comptes, ses tiers, sa paie) ; un refus nomme le premier défaut (`mission.…`), rien n’est écrit. Acceptée, elle est créée et son corrigé est joué en arrière-plan à partir de `answer` : `mission_get` dit quand il est enregistré (`playing`, `to_review`) ou pourquoi son jeu a été refusé (`failed`). L’enseignant relit ce corrigé dans Peyra (lien `link`, « J’ai relu le corrigé ») avant que la mission puisse être donnée (`mission_assign`). Ses pièces sont générées dans le modèle : il faut pouvoir le modifier, sinon travaille sur une copie. `dryRun: true` : la vérification seule. Compté dans le quota des écritures sur les classes.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['templateId', 'document'],
            'properties' => [
                'templateId' => ['type' => 'integer', 'description' => 'Le modèle publié, lu par `template_list`.'],
                'document' => ['type' => ['object', 'string'], 'description' => 'La mission, au format de `format_guide` (partie « Missions »).'],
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
        $template = $this->calls->template($call);
        $document = McpMissionCalls::document($call);
        $this->calls->mayWritePieces($template, $document);
        if ($call->arguments->bool('dryRun')) {
            $trial = $this->missions->trial($template, $document);
            if (!$trial->isAccepted()) {
                throw McpBuildCalls::refused($trial->refusal ?? throw new \LogicException('A refused mission says why.'));
            }

            return McpToolResult::data([
                'accepted' => true,
                'mission' => McpMissionCalls::summary($trial),
                'then' => 'La mission passe : rappelle sans `dryRun` pour la créer.',
                'written' => 'rien',
            ]);
        }
        $this->quotas->take($call->user, ConnectorQuota::ClassWrite, $call->now);
        try {
            $made = $this->missions->create($template, $document, $call->user, McpMissionCalls::origin($call), $call->now);
        } catch (MissionRefused $refused) {
            throw McpMissionCalls::refusedBy($refused);
        }
        if ($made instanceof BuildRefusal) {
            throw McpBuildCalls::refused($made);
        }

        return McpToolResult::data([
            'missionId' => $made->getId(),
            'templateId' => $template->getId(),
            'state' => 'playing',
            'link' => $this->links->reviewTab($made),
            'then' => 'La mission est créée ; Peyra joue son corrigé en arrière-plan. Relis `mission_get` : `to_review` quand il est enregistré, `failed` avec ses raisons sinon (corrige par `mission_update`). Donne alors le lien à l’enseignant : il relit le corrigé dans Peyra (« J’ai relu le corrigé ») avant que la mission puisse être donnée.',
        ]);
    }
}
