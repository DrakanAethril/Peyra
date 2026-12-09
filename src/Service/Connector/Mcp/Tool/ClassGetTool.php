<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpClasses;

/**
 * `class_get` (conception § 17.13.1): a class's students and the groups of the teacher's distributions in it - one of
 * the two tools a student's name crosses (§ 17.7.2).
 */
final readonly class ClassGetTool implements McpTool
{
    public function __construct(private McpClasses $classes)
    {
    }

    public function name(): string
    {
        return 'class_get';
    }

    public function title(): string
    {
        return 'Une classe';
    }

    public function description(): string
    {
        return 'Donne les étudiants d’une classe (`studentId`, « Prénom Nom », groupes de l’annuaire) et les groupes des distributions en groupes de l’enseignant dans cette classe (membres et profil de chacun). Les noms ne servent qu’à parler de la classe avec l’enseignant : ne les recopie pas ailleurs.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'classId' => ['type' => 'integer', 'description' => 'La classe, lue par `class_list`.'],
            ],
            'required' => ['classId'],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        return McpToolResult::data($this->classes->get($call->user, $this->classes->schoolClass($call->requiredId('classId'))));
    }
}
