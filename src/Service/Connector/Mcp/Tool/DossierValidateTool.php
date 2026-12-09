<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Connector\ConnectorQuota;
use App\Security\Voter\DossierBuildVoter;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpFit;
use App\Service\Dossier\Build\Construction\BuildTrial;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/**
 * `dossier_validate` (conception § 17.7.4): a chunk read and checked as `dossier_add` would, against the construction's
 * installed chunks (`buildId`) or, for `societe`, against nothing - and never written: `{accepted, preview, report}` or
 * the refusal of § 17.4.3. Counted in the quota `dossier_build_validate`.
 */
final readonly class DossierValidateTool implements McpTool
{
    public function __construct(
        private McpBuildCalls $calls,
        private McpQuotas $quotas,
        private DossierBuilds $builds,
    ) {
    }

    public function name(): string
    {
        return 'dossier_validate';
    }

    public function title(): string
    {
        return 'Vérifier un morceau';
    }

    public function description(): string
    {
        return 'Vérifie un morceau de dossier sans rien écrire : lu et contrôlé comme `dossier_add` le ferait, contre les morceaux déjà installés de la construction (`buildId`, obligatoire pour tout morceau après `societe`). Rend `{accepted: true, preview, report}` - ce que Peyra calculerait (pièces, écritures dérivées, trésorerie, bulletins) et le rapport de vraisemblance - ou le refus : le premier défaut, avec son chemin, son code, son message et la correction à faire. Compté dans le quota des validations.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['document'],
            'properties' => [
                'document' => ['type' => ['object', 'string'], 'description' => 'Le morceau, au format de `format_guide` (objet JSON, ou son texte).'],
                'buildId' => ['type' => 'integer', 'description' => 'La construction, pour tout morceau après `societe`.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $build = $call->arguments->has('buildId') ? $this->calls->build($call, DossierBuildVoter::VIEW) : null;
        $document = McpBuildCalls::document($call);
        $this->quotas->take($call->user, ConnectorQuota::BuildValidate, $call->now);
        $trial = $this->builds->trial($build, $document);
        if (!$trial instanceof BuildTrial) {
            throw McpBuildCalls::refused($trial);
        }

        return McpToolResult::data(self::accepted($trial));
    }

    /** @return array<string, mixed> the answer of an accepted chunk, its preview cut under 30 Ko */
    public static function accepted(BuildTrial $trial): array
    {
        return McpFit::cut([
            'accepted' => true,
            'chunk' => $trial->document->kind->value,
            'written' => 'rien : ce morceau n’est pas enregistré',
            'preview' => $trial->preview->toArray(),
            'report' => $trial->report->toArray(),
        ], 'preview', ['pieces', 'amounts', 'settlements', 'payslips', 'derived', 'cash']);
    }
}
