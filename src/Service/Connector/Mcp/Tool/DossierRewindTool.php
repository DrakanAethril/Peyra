<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Dossier\DossierBuild;
use App\Enum\Connector\ConnectorQuota;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\DossierBuildRepository;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpDestructiveTool;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/**
 * `dossier_rewind` (conception § 17.5.5, § 17.7.4): « Revenir avant un morceau » of a construction still « en
 * construction », through DossierBuilds::rewind() - the template returned to the chunk's step point, the chunks from it on
 * marked « revenu ». A destructive tool (McpDestructiveTool: it takes installed chunks out of the template). Counted in the quota `dossier_build_write`; the instructions ask for the teacher's agreement first.
 */
final readonly class DossierRewindTool implements McpDestructiveTool
{
    public function __construct(
        private McpBuildCalls $calls,
        private McpQuotas $quotas,
        private DossierBuilds $builds,
        private DossierBuildRepository $buildRepository,
        private DossierBuildChunkRepository $chunks,
    ) {
    }

    public function name(): string
    {
        return 'dossier_rewind';
    }

    public function title(): string
    {
        return 'Revenir avant un morceau';
    }

    public function description(): string
    {
        return 'Ramène une construction encore « en construction » à l’état d’avant un de ses morceaux installés (`beforeChunk`, son rang, jamais le morceau `societe`) : ce morceau et ceux d’après sont retirés du modèle, qui attend de nouveau ce morceau. Rend `{state, rewound: [rangs]}`. Refusé après `dossier_finish`. Demande l’accord de l’enseignant avant de l’appeler. Compté dans le quota des écritures.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['buildId', 'beforeChunk'],
            'properties' => [
                'buildId' => ['type' => 'integer', 'description' => 'La construction.'],
                'beforeChunk' => ['type' => 'integer', 'description' => 'Le rang du morceau avant lequel revenir (`dossier_get`, vue `summary`).'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $build = $this->calls->build($call);
        $rank = $call->requiredId('beforeChunk');
        $busy = $this->calls->busy($build);
        if (null !== $busy) {
            return $busy;
        }
        $this->quotas->take($call->user, ConnectorQuota::BuildWrite, $call->now);
        $buildId = (int) $build->getId();
        $ranks = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            if ($chunk->getRank() >= $rank) {
                $ranks[] = $chunk->getRank();
            }
        }
        try {
            $count = $this->builds->rewind($call->user, $build, $rank, McpBuildCalls::connection($call), $call->now);
        } catch (DossierBuildRefused $refused) {
            return $this->calls->answerRefused($build, $refused);
        }
        // The return clears the unit of work: the construction is read again.
        $build = $this->buildRepository->find($buildId);
        sort($ranks);

        return McpToolResult::data([
            'state' => $build instanceof DossierBuild ? $build->getState()->value : null,
            'rewound' => \array_slice($ranks, 0, $count),
            'then' => \sprintf('Le modèle est revenu avant le morceau n° %d : `dossier_get` (vue `summary`) dit ce que Peyra attend maintenant.', $rank),
        ]);
    }
}
