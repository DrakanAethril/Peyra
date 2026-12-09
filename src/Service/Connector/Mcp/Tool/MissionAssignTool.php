<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Tool;

use App\Enum\Connector\ConnectorQuota;
use App\Service\Connector\Mcp\McpBuildCalls;
use App\Service\Connector\Mcp\McpQuotas;
use App\Service\Connector\Mcp\McpTool;
use App\Service\Connector\Mcp\McpToolCall;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpClasses;
use App\Service\Connector\Mcp\Reading\McpLinks;
use App\Service\Connector\Mcp\Reading\McpMissions;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionRefused;

/**
 * `mission_assign` (conception § 17.13.2, step 10.16a): « Donner la mission » to one of the teacher's distributions,
 * through the screen's own door (MissionAssignments::give()) - a built mission carries the dossiers to its date and plays
 * its `setup` there first. With `dryRun`, the récapitulatif and nothing written. Only a mission whose answer key is
 * recorded and reviewed is given this way (§ 17.13.2: « Une mission ne se donne qu'avec un corrigé relu »). Counted in the class
 * quota.
 */
final readonly class MissionAssignTool implements McpTool
{
    public function __construct(
        private McpMissions $missions,
        private McpClasses $classes,
        private AnswerKeyStatus $answerKeys,
        private MissionAssignments $assignments,
        private McpQuotas $quotas,
        private McpLinks $links,
    ) {
    }

    public function name(): string
    {
        return 'mission_assign';
    }

    public function title(): string
    {
        return 'Donner une mission à une distribution';
    }

    public function description(): string
    {
        return 'Donne une mission de l’enseignant (`missionId`, `mission_list`) à une de ses distributions du même modèle (`distributionId`, `class_list`) : ses réglages valent dès lors pour les dossiers de la distribution, qui la remplace comme mission courante. `dueAt` : l’échéance, « AAAA-MM-JJ » (à 18:00) ou « AAAA-MM-JJTHH:MM » ; une mission construite propose la sienne (`due_days`). Une mission construite avance les dossiers à sa date et y joue sa mise en place (`setup`) : elle se donne quand toutes les copies de la distribution sont prêtes. Seule une mission dont le corrigé est enregistré et relu se donne ainsi : un corrigé joué par Peyra depuis les gestes de `mission_create` se relit dans Peyra (« J’ai relu le corrigé ») ; donne le lien à l’enseignant. Appelle d’abord `dryRun: true` : montre le récapitulatif (`sentence`) à l’enseignant et attends son accord explicite. Compté dans le quota des écritures sur les classes.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['missionId', 'distributionId'],
            'properties' => [
                'missionId' => ['type' => 'integer', 'description' => 'La mission, lue par `mission_list`.'],
                'distributionId' => ['type' => 'integer', 'description' => 'La distribution, lue par `class_list`.'],
                'dueAt' => ['type' => 'string', 'description' => 'L’échéance : « AAAA-MM-JJ » (à 18:00) ou « AAAA-MM-JJTHH:MM ». Facultative pour une mission construite.'],
                'dryRun' => ['type' => 'boolean', 'description' => 'Vrai : le récapitulatif seulement, rien n’est donné.'],
            ],
        ];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function call(McpToolCall $call): McpToolResult
    {
        $mission = $this->missions->mission($call->requiredId('missionId'));
        $distribution = $this->classes->distribution($call->requiredId('distributionId'));
        $dueAt = $this->dueAt($call) ?? $this->missions->proposedDue($mission, $call->now) ?? throw new McpToolException('L’argument « dueAt » est obligatoire : l’échéance, « AAAA-MM-JJ » ou « AAAA-MM-JJTHH:MM ».');
        $unready = $this->answerKeys->giftRefusal($mission) ?? ($this->answerKeys->isRecorded($mission) ? null : 'Le corrigé de cette mission n’est pas enregistré : elle ne se donne pas par le connecteur. L’enseignant le joue et l’enregistre dans Peyra (onglet Corrigé de la mission).');
        if (null !== $unready) {
            throw McpToolException::withData($unready, ['refused' => ['code' => $this->answerKeys->awaitsReview($mission) ? 'mission.review' : 'mission.answer_key', 'message' => $unready], 'link' => $this->links->reviewTab($mission), 'written' => 'rien']);
        }
        if ($call->arguments->bool('dryRun')) {
            $faults = $this->assignments->refusals($mission, $distribution, $dueAt, $call->now);

            return McpToolResult::data($this->missions->assignRecap($mission, $distribution, $dueAt, $this->classes->current($distribution)) + [
                'faults' => $faults,
                'then' => [] === $faults ? 'Montre ce récapitulatif à l’enseignant ; ne donne la mission (sans `dryRun`) qu’avec son accord explicite.' : 'La mission ne peut pas être donnée ainsi : corrige ce que dit `faults`.',
                'written' => 'rien',
            ]);
        }
        $this->quotas->take($call->user, ConnectorQuota::ClassWrite, $call->now);
        $connection = McpBuildCalls::connection($call);
        try {
            $assignment = $this->assignments->give($mission, $distribution, $dueAt, $call->user, $call->now, 'via Claude'.(null === $connection ? '' : ', connexion n° '.$connection));
        } catch (MissionRefused $refused) {
            $message = implode(' ', $refused->errors);
            throw McpToolException::withData('' === $message ? $refused->getMessage() : $message, ['refused' => ['code' => 'mission', 'errors' => $refused->errors], 'written' => 'rien']);
        }

        return McpToolResult::data([
            'assignmentId' => $assignment->getId(),
            'missionId' => $mission->getId(),
            'distributionId' => $distribution->getId(),
            'dueAt' => $assignment->getDueAt()->format(\DATE_ATOM),
            'link' => $this->links->follow($assignment),
            'then' => 'La mission est donnée : son avancement se lit par `class_activity` et `class_progress`, et dans Peyra (`link`).',
        ]);
    }

    /** @throws McpToolException */
    private function dueAt(McpToolCall $call): ?\DateTimeImmutable
    {
        $typed = trim($call->arguments->string('dueAt'));
        if ('' === $typed) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $typed);
        if (false !== $day && $day->format('Y-m-d') === $typed) {
            return $day->setTime(18, 0);
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $typed);
        if (false !== $moment && $moment->format('Y-m-d\TH:i') === $typed) {
            return $moment;
        }

        throw new McpToolException(\sprintf('`dueAt` s’écrit « AAAA-MM-JJ » ou « AAAA-MM-JJTHH:MM » (reçu « %s »).', $typed));
    }
}
