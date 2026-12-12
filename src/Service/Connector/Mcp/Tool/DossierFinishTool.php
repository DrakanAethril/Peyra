<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Connector\ConnectorQuota;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/**
 * `dossier_finish` (conception § 17.5.6, § 17.7.4): « Terminer et contrôler » through DossierBuilds::finish() - refused
 * with what is missing; the check then runs in the background and is read with `dossier_get` (view `check`). Counted in
 * the quota `dossier_build_write`.
 */
final readonly class DossierFinishTool implements McpTool
{
    public function __construct(
        private McpBuildCalls $calls,
        private McpQuotas $quotas,
        private DossierBuilds $builds,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'dossier_finish';
    }

    public function title(): string
    {
        return 'Terminer et contrôler';
    }

    public function description(): string
    {
        return 'Termine une construction dont tous les morceaux sont envoyés et installés (`societe`, `ouverture`, `scenario`, chaque mois jusqu’à la date du dossier, `missions` si la paie déclare un écart voulu) : Peyra lance le contrôle automatique et le modèle ne se modifie plus que dans Peyra. Rend `{state: "checking", link}` ; le résultat se lit avec `dossier_get` (vue `check`). Un refus dit ce qui manque. Le modèle reste un brouillon jusqu’à sa publication. Compté dans le quota des écritures.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['buildId'],
            'properties' => ['buildId' => ['type' => 'integer', 'description' => 'La construction.']],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $build = $this->calls->build($call);
        $busy = $this->calls->busy($build);
        if (null !== $busy) {
            return $busy;
        }
        $this->quotas->take($call->user, ConnectorQuota::BuildWrite, $call->now);
        try {
            $this->builds->finish($call->user, $build, McpBuildCalls::connection($call), $call->now);
        } catch (DossierBuildRefused $refused) {
            return $this->calls->answerRefused($build, $refused);
        }

        return McpToolResult::data([
            'state' => $build->getState()->value,
            'stateLabel' => $build->getState()->label(),
            'link' => $this->links->build($build),
            'then' => 'Le contrôle automatique tourne en arrière-plan : lis son résultat avec `dossier_get` (vue `check`). Donne le lien à l’enseignant pour qu’il relise le dossier.',
        ]);
    }
}
