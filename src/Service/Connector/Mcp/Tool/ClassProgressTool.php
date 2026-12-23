<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpClasses;

/**
 * `class_progress` (conception § 17.13.1): where each copy of a distribution stands on a mission, by student or group,
 * as the live follow-up and the correction read it - one of the two tools a student's name crosses (§ 17.7.2). Nothing
 * of a dossier's content: tasks, states, gaps in words, levels decided.
 */
final readonly class ClassProgressTool implements McpTool
{
    public function __construct(private McpClasses $classes)
    {
    }

    public function name(): string
    {
        return 'class_progress';
    }

    public function title(): string
    {
        return 'Avancement par étudiant';
    }

    public function description(): string
    {
        return 'Donne l’avancement de chaque copie d’une distribution de l’enseignant (`distributionId` : sa dernière mission donnée ; ou `assignmentId` : une mission donnée précise), par étudiant ou par groupe : état de la copie, état sur la mission (`preparing` : son dossier est encore amené au début de la mission, `not_started`, `in_progress`, `blocked`, `submitted`), minutes bloquées, rendu et retard, tâches faites, dernière activité, écarts au corrigé par activité, positionnements déjà décidés. Avec `studentId`, le détail de sa copie : chaque tâche et chaque écart en clair. Ne lit jamais le contenu d’un dossier ; les noms ne servent qu’à parler de la classe avec l’enseignant.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'distributionId' => ['type' => 'integer', 'description' => 'La distribution (`class_list`).'],
                'assignmentId' => ['type' => 'integer', 'description' => 'Ou une mission donnée (`class_list`).'],
                'studentId' => ['type' => 'integer', 'description' => 'Un étudiant (`class_get`) : le détail de sa copie.'],
                'page' => ['type' => 'integer', 'description' => 'Page, à partir de 1.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $assignmentId = $call->arguments->int('assignmentId');
        $distributionId = $call->arguments->int('distributionId');
        if (null !== $assignmentId) {
            $assignment = $this->classes->assignment($assignmentId);
            $distribution = $assignment->getDistribution();
        } elseif (null !== $distributionId) {
            $distribution = $this->classes->distribution($distributionId);
            $assignment = $this->classes->current($distribution);
        } else {
            throw new McpToolException('Donne `distributionId` ou `assignmentId`, lus par `class_list`.');
        }

        return McpToolResult::data($this->classes->progress($distribution, $assignment, $call->arguments->int('studentId'), $call->page(), $call->now));
    }
}
