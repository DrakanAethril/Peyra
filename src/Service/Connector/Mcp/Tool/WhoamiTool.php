<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Entity\Identity\User;
use App\Enum\Connector\ConnectorQuota;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildRepository;
use App\Service\Connector\ConnectorSetting;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Dossier\Build\Construction\DossierBuilds;

/** `whoami`: who the connector acts for, what is open to them, and what they have under construction. */
final readonly class WhoamiTool implements McpTool
{
    public function __construct(
        private ConnectorSetting $setting,
        private DossierBuildRepository $builds,
        private McpQuotas $quotas,
    ) {
    }

    public function name(): string
    {
        return 'whoami';
    }

    public function title(): string
    {
        return 'Qui suis-je ?';
    }

    public function description(): string
    {
        return 'Dit pour quel enseignant tu agis dans Peyra (son nom tel que Peyra l’affiche, administrateur ou non), le réglage du connecteur, les quotas (constructions en cours, et ce qui reste dans l’heure des écritures, des validations et des écritures sur les classes) et ses constructions de dossiers modèles non publiées. À appeler au début d’une conversation, pour reprendre une construction commencée plus tôt.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $teacher = $call->user;
        $running = [];
        foreach ($this->builds->findBy(['author' => $teacher], ['id' => 'DESC']) as $build) {
            if (DossierBuildState::Published === $build->getState()) {
                continue;
            }
            $running[] = [
                'buildId' => $build->getId(),
                'templateId' => $build->getTemplate()->getId(),
                'title' => $build->getTemplate()->getLibraryTitle(),
                'state' => $build->getState()->value,
                'stateLabel' => $build->getState()->label(),
            ];
        }

        return McpToolResult::data([
            'teacher' => ['displayName' => $teacher->getDisplayName()],
            'administrator' => $teacher->isAdministrator(),
            'connector' => ['access' => $this->setting->current()->value, 'accessLabel' => $this->setting->current()->label()],
            'quotas' => [
                'buildingConstructions' => ['limit' => DossierBuilds::BUILDING_LIMIT, 'used' => $this->builds->countBuilding($teacher)],
                ...$this->hourly($teacher),
            ],
            'constructions' => $running,
        ]);
    }

    /** @return array<string, array{limit: int, remaining: int, per: string}> what is left this hour of each limiter, read without counting */
    private function hourly(User $teacher): array
    {
        $quotas = [];
        foreach (ConnectorQuota::cases() as $quota) {
            $quotas[$quota->value] = [...$this->quotas->remaining($teacher, $quota), 'per' => 'heure'];
        }

        return $quotas;
    }
}
