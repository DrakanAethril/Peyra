<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Dossier\DossierBuildChunk;
use App\Enum\Connector\ConnectorQuota;
use App\Security\Voter\DossierBuildVoter;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Dossier\Build\Construction\BuildTrial;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/**
 * `dossier_add` (conception § 17.7.4): the next chunk of a construction, through DossierBuilds::add() - validated against
 * the history, kept, installed in the background. Its refusal is noted on the construction (the view `refusals`). One
 * chunk installs at a time: the next one is answered « occupé » - a plain result, not `isError` - before any quota is
 * taken (§ 17.7.7). With `dryRun`, it is `dossier_validate` on that construction.
 */
final readonly class DossierAddTool implements McpTool
{
    public function __construct(
        private McpBuildCalls $calls,
        private McpQuotas $quotas,
        private DossierBuilds $builds,
    ) {
    }

    public function name(): string
    {
        return 'dossier_add';
    }

    public function title(): string
    {
        return 'Envoyer un morceau';
    }

    public function description(): string
    {
        return 'Envoie le morceau suivant d’une construction (`ouverture`, `scenario`, chaque mois `operations` et `paie`, enfin `missions`). Peyra le vérifie contre les morceaux installés, le garde et l’installe en arrière-plan : rend `{chunk: {rank, kind, period}, state: "installing", retryAfterSeconds}`. Un refus nomme le premier défaut (chemin, code, message, correction) ; rien n’est écrit : corrige et renvoie le morceau entier. Pendant qu’un morceau s’installe, le suivant est répondu `{busy: true, retryAfterSeconds}` : ce n’est pas un échec, rien n’est écrit ni compté ; renvoie-le après ce délai. Avec `dryRun: true`, rien n’est écrit : c’est `dossier_validate`. Compté dans le quota des écritures (des validations en `dryRun`).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['buildId', 'document'],
            'properties' => [
                'buildId' => ['type' => 'integer', 'description' => 'La construction.'],
                'document' => ['type' => ['object', 'string'], 'description' => 'Le morceau, au format de `format_guide`.'],
                'dryRun' => ['type' => 'boolean', 'description' => 'Vrai : vérifier seulement, comme `dossier_validate`.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        if ($call->arguments->bool('dryRun')) {
            $build = $this->calls->build($call, DossierBuildVoter::VIEW);
            $document = McpBuildCalls::document($call);
            $this->quotas->take($call->user, ConnectorQuota::BuildValidate, $call->now);
            $trial = $this->builds->trial($build, $document);
            if (!$trial instanceof BuildTrial) {
                throw McpBuildCalls::refused($trial);
            }

            return McpToolResult::data(DossierValidateTool::accepted($trial));
        }

        $build = $this->calls->build($call);
        $document = McpBuildCalls::document($call);
        $busy = $this->calls->busy($build);
        if (null !== $busy) {
            return $busy;
        }
        $this->quotas->take($call->user, ConnectorQuota::BuildWrite, $call->now);
        try {
            $chunk = $this->builds->add($call->user, $build, $document, McpBuildCalls::connection($call), $call->now);
        } catch (DossierBuildRefused $refused) {
            return $this->calls->answerRefused($build, $refused);
        }
        if (!$chunk instanceof DossierBuildChunk) {
            throw McpBuildCalls::refused($chunk);
        }
        $from = $chunk->getPeriodFrom();
        $to = $chunk->getPeriodTo();

        return McpToolResult::data([
            'chunk' => [
                'rank' => $chunk->getRank(),
                'kind' => $chunk->getKind()->value,
                'period' => null === $from ? null : ['from' => $from->format('Y-m-d'), 'to' => $to?->format('Y-m-d')],
            ],
            'state' => 'installing',
            'retryAfterSeconds' => DossierBuilds::BUSY_SECONDS,
            'then' => 'Le morceau s’installe : `dossier_get` (vue `summary`) dit quand il est installé et ce que Peyra attend ensuite ; lis ce qu’il a calculé (vue `month`) avant le mois suivant.',
        ]);
    }
}
