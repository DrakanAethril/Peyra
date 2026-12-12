<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Enum\Connector\ConnectorQuota;
use App\Enum\Dossier\BuildChunkKind;
use App\Repository\Dossier\DossierRepository;
use App\Security\Voter\TemplateVoter;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `dossier_create` (conception § 17.7.4): a construction begun from its chunk `societe`, or « Prolonger » a template the
 * teacher may duplicate (`continueFrom`, TemplateVoter::DUPLICATE asked first, as « Dupliquer » does) under a new title.
 * Through DossierBuilds alone; counted in the quota `dossier_build_write`.
 */
final readonly class DossierCreateTool implements McpTool
{
    public function __construct(
        private McpQuotas $quotas,
        private DossierBuilds $builds,
        private DossierRepository $dossiers,
        private AuthorizationCheckerInterface $authorization,
        private McpLinks $links,
        private McpBuildCalls $calls,
    ) {
    }

    public function name(): string
    {
        return 'dossier_create';
    }

    public function title(): string
    {
        return 'Commencer une construction';
    }

    public function description(): string
    {
        return 'Commence la construction d’un dossier modèle, de deux façons. Avec `document` (le morceau `societe`) : Peyra crée le modèle, brouillon visible du seul enseignant, et installe ce premier morceau. Avec `continueFrom` (un `templateId` de `template_list` que l’enseignant peut dupliquer) et `title` : Peyra copie ce modèle sous ce titre et le prolonge ; la construction attend alors le morceau `scenario` de la période ajoutée. Rend `{buildId, templateId, state, next, link}`. Trois constructions en cours au plus par enseignant. Compté dans le quota des écritures.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'document' => ['type' => ['object', 'string'], 'description' => 'Le morceau `societe`, au format de `format_guide`.'],
                'continueFrom' => ['type' => 'integer', 'description' => 'Le modèle à prolonger (`templateId`), à la place de `document`.'],
                'title' => ['type' => 'string', 'description' => 'Avec `continueFrom` : le titre du nouveau modèle.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $prolongs = $call->arguments->has('continueFrom');
        if ($prolongs === $call->arguments->has('document')) {
            throw new McpToolException('Donne soit `document` (le morceau `societe`), soit `continueFrom` (le modèle à prolonger) et `title` - l’un des deux.');
        }
        if ($prolongs) {
            $source = $this->dossiers->find($call->requiredId('continueFrom'));
            if (!$source instanceof Dossier || !$source->isTemplate() || !$this->authorization->isGranted(TemplateVoter::DUPLICATE, $source)) {
                throw new McpToolException('Modèle introuvable : donne le `templateId` d’un modèle que tu peux dupliquer (`template_list`).');
            }
            $title = $call->requiredString('title');
            $this->quotas->take($call->user, ConnectorQuota::BuildWrite, $call->now);
            try {
                $build = $this->builds->continueFrom($call->user, $source, $title, McpBuildCalls::connection($call), $call->now);
            } catch (DossierBuildRefused $refused) {
                return $this->calls->answerRefused(null, $refused);
            }

            return McpToolResult::data($this->answer($build, BuildChunkKind::Scenario, 'Le modèle est copié ; envoie le morceau `scenario` de la période ajoutée (avec `dossier_date`).'));
        }

        $document = McpBuildCalls::document($call);
        $this->quotas->take($call->user, ConnectorQuota::BuildWrite, $call->now);
        try {
            $build = $this->builds->create($call->user, $document, McpBuildCalls::connection($call), $call->now);
        } catch (DossierBuildRefused $refused) {
            return $this->calls->answerRefused(null, $refused);
        }
        if (!$build instanceof DossierBuild) {
            throw McpBuildCalls::refused($build);
        }

        return McpToolResult::data($this->answer($build, BuildChunkKind::Opening, \sprintf('Le morceau `societe` s’installe : `dossier_get` (vue `summary`) dit quand il est installé ; envoie ensuite le morceau `ouverture` avec `dossier_add`. Réessaie dans %d secondes si Peyra répond « occupé ».', DossierBuilds::BUSY_SECONDS)));
    }

    /** @return array<string, mixed> */
    private function answer(DossierBuild $build, BuildChunkKind $next, string $then): array
    {
        $template = $build->getTemplate();

        return [
            'buildId' => $build->getId(),
            'templateId' => $template->getId(),
            'title' => $template->getLibraryTitle(),
            'state' => $build->getState()->value,
            'stateLabel' => $build->getState()->label(),
            'next' => $next->value,
            'then' => $then,
            'link' => $this->links->build($build),
        ];
    }
}
