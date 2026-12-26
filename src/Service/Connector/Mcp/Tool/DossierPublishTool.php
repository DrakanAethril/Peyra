<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Dossier\DossierBuildState;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpFit;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Dossier\Build\Construction\BuildPublication;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/**
 * `dossier_publish` (conception § 17.5.7, update of 2026-12-08): with `dryRun`, the recap « Publier » shows - the check,
 * the report, the names to read again, the pièces not printed, the sentences of the attestation, the link -; without it, the publication
 * through the screen's own door, DossierBuilds::publish(): refused without a green check or without every answer of the
 * teacher's attestation - a third one when pièces are missing (15.R), passed as `attest`. Neither counts in a quota (§ 17.7.7 names none for it).
 */
final readonly class DossierPublishTool implements McpTool
{
    public function __construct(
        private McpBuildCalls $calls,
        private DossierBuilds $builds,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'dossier_publish';
    }

    public function title(): string
    {
        return 'Publier un dossier modèle';
    }

    public function description(): string
    {
        return \sprintf('Publie le modèle d’une construction dont le contrôle automatique est vert (« À relire ») : il devient un modèle ordinaire, que l’enseignant peut distribuer. Appelle d’abord `dryRun: true` : le récapitulatif (contrôle, rapport de vraisemblance, noms écrits dans le modèle à relire, lien) ; montre-le, puis demande à l’enseignant s’il confirme « %s » et « %s ». Ne publie qu’avec ses « oui », passés dans `attest` (`reviewed`, `noRealData`). Si des pièces ne sont pas imprimées (`unprintedPieces`), `attestation` porte une troisième phrase : dis-lui lesquelles, il peut « Réessayer l’impression » sur la page ; son « oui » se passe dans `withoutPieces`. Refusé sans contrôle vert ou sans ces attestations.', BuildPublication::REVIEWED, BuildPublication::NO_REAL_DATA);
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['buildId'],
            'properties' => [
                'buildId' => ['type' => 'integer', 'description' => 'La construction.'],
                'dryRun' => ['type' => 'boolean', 'description' => 'Vrai : le récapitulatif seulement, rien n’est publié.'],
                'attest' => [
                    'type' => 'object',
                    'description' => 'Les réponses de l’enseignant, données par lui.',
                    'properties' => [
                        'reviewed' => ['type' => 'boolean', 'description' => BuildPublication::REVIEWED.'.'],
                        'noRealData' => ['type' => 'boolean', 'description' => BuildPublication::NO_REAL_DATA.'.'],
                        'withoutPieces' => ['type' => 'boolean', 'description' => 'Seulement si `unprintedPieces` n’est pas vide : il publie le modèle sans ces pièces.'],
                    ],
                ],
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
        $link = $this->links->build($build);
        if ($call->arguments->bool('dryRun')) {
            $recap = $this->builds->publication($build);

            return McpToolResult::data(McpFit::cut([
                'templateId' => $recap->templateId,
                'title' => $recap->title,
                'state' => $recap->state->value,
                'stateLabel' => $recap->state->label(),
                'publishable' => $recap->publishable,
                'check' => $recap->check,
                'report' => $recap->report,
                'names' => ['company' => $recap->company, 'thirdParties' => $recap->thirdParties, 'employees' => $recap->employees],
                'unprintedPieces' => $recap->unprinted,
                'attestation' => $recap->attestation(),
                'link' => $link,
                'then' => $recap->publishable
                    ? 'Montre ce récapitulatif et le lien à l’enseignant, puis pose-lui les questions de `attestation` ; ne publie (sans `dryRun`, avec `attest`) qu’avec tous ses « oui ».'
                    : 'Le contrôle n’est pas vert : la construction ne se publie pas encore. `dossier_get` (vue `check`) dit ce qui est à corriger.',
                'written' => 'rien',
            ], 'names', ['thirdParties', 'employees']));
        }

        $attest = $call->arguments->object('attest');
        $templateId = $build->getTemplate()->getId();
        $title = $build->getTemplate()->getLibraryTitle();
        try {
            $this->builds->publish($call->user, $build, $attest->bool('reviewed'), $attest->bool('noRealData'), McpBuildCalls::connection($call), $call->now, $attest->bool('withoutPieces'));
        } catch (DossierBuildRefused $refused) {
            return $this->calls->answerRefused($build, $refused);
        }

        return McpToolResult::data([
            'published' => true,
            'templateId' => $templateId,
            'title' => $title,
            'state' => DossierBuildState::Published->value,
            'link' => $link,
            'then' => 'Le modèle est publié : il est dans la bibliothèque de l’enseignant, prêt à être distribué - dans Peyra, ou par `distribution_create` (`dryRun` d’abord) si l’enseignant le demande.',
        ]);
    }
}
