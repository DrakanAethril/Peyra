<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpClasses;

/**
 * `class_activity` (conception § 17.13.1): figures only - who worked day by day in the teacher's distributions, and
 * for each mission given where the copies stand, the tasks done, the correction and the most frequent gaps.
 */
final readonly class ClassActivityTool implements McpTool
{
    public function __construct(private McpClasses $classes)
    {
    }

    public function name(): string
    {
        return 'class_activity';
    }

    public function title(): string
    {
        return 'Activité d’une classe';
    }

    public function description(): string
    {
        return \sprintf('Donne des chiffres, sans aucun nom, sur une classe (`classId` : toutes les distributions de l’enseignant dans la classe) ou une distribution (`distributionId`) : le nombre d’étudiants actifs chaque jour (du `from` au `to`, les %d derniers jours par défaut, %d jours au plus), et pour chaque mission donnée les copies par état (pas commencée, en cours, bloquée, rendue), les rendus en retard, l’avancement des tâches, la correction (corrigé, positionnements décidés par activité) et les écarts les plus fréquents. Le détail par étudiant est dans `class_progress`.', McpClasses::DEFAULT_DAYS, McpClasses::MAX_DAYS);
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'classId' => ['type' => 'integer', 'description' => 'La classe (`class_list`).'],
                'distributionId' => ['type' => 'integer', 'description' => 'Ou une seule distribution de l’enseignant (`class_list`).'],
                'from' => ['type' => 'string', 'description' => 'Premier jour, « AAAA-MM-JJ ».'],
                'to' => ['type' => 'string', 'description' => 'Dernier jour, « AAAA-MM-JJ » (aujourd’hui par défaut).'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $distributionId = $call->arguments->int('distributionId');
        if (null !== $distributionId) {
            $distributions = [$this->classes->distribution($distributionId)];
        } elseif ($call->arguments->has('classId')) {
            $distributions = $this->classes->ownIn($call->user, $this->classes->schoolClass($call->requiredId('classId')));
        } else {
            throw new McpToolException('Donne `classId` (une classe) ou `distributionId` (une distribution), lus par `class_list`.');
        }
        $to = $call->optionalDate('to') ?? $call->now->setTime(0, 0);
        $from = $call->optionalDate('from') ?? $to->modify(\sprintf('-%d days', McpClasses::DEFAULT_DAYS - 1));
        if ($from > $to) {
            throw new McpToolException('`from` doit précéder `to`.');
        }
        if ($from->diff($to)->days >= McpClasses::MAX_DAYS) {
            throw new McpToolException(\sprintf('Période trop longue : %d jours au plus.', McpClasses::MAX_DAYS));
        }

        return McpToolResult::data($this->classes->activity($distributions, $from, $to, $call->now));
    }
}
