<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpClasses;

/**
 * `class_list` (conception § 17.13.1): the year's classes as Classes › Classes de l'année lists them, with the teacher's
 * distributions in each and the missions given to them. Figures, no student's name.
 */
final readonly class ClassListTool implements McpTool
{
    public function __construct(private McpClasses $classes)
    {
    }

    public function name(): string
    {
        return 'class_list';
    }

    public function title(): string
    {
        return 'Classes et distributions';
    }

    public function description(): string
    {
        return 'Liste les classes de l’année comme l’écran Classes les montre (`mine` : l’enseignant y enseigne), avec l’effectif, les distributions de l’enseignant dans chacune (`distributionId`, dossier modèle, mode individuel ou en groupes, date de départ, copies prêtes, en préparation ou en échec) et les missions données à ces distributions (`assignmentId`, échéance). Aucun nom d’étudiant. Point de départ de `class_get`, `class_activity` et `class_progress`. Les épreuves n’y figurent pas.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'year' => ['type' => 'string', 'description' => 'L’année scolaire, « 2026-2027 » (l’année courante par défaut).'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        return McpToolResult::data($this->classes->classes($call->user, trim($call->arguments->string('year'))));
    }
}
