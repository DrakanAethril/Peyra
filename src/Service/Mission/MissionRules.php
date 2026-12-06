<?php

declare(strict_types=1);

namespace App\Service\Mission;

use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;

/**
 * What a mission's tabs must hold (step 2.9a), pure: each check answers its faults by field, empty
 * when the values may be written. Texts are trimmed by the caller's reader.
 */
final class MissionRules
{
    public const int TITLE_MAX = 120;
    public const int STATEMENT_MAX = 6000;
    public const int TASKS_MAX = 20;
    public const int TASK_TITLE_MAX = 160;
    public const int TASK_INSTRUCTION_MAX = 2000;
    public const int RESPONSES_MAX = 20;
    public const int RESPONSE_COMMENT_MAX = 500;
    public const int RESPONSE_DELAY_MAX = 365;
    public const int RESPONSE_COUNT_MAX = 99;

    /** A mission played on Sage is followed by tasks the student declares (conception § 15): Peyra sees nothing of Sage. */
    public const string SAGE_TASKS = 'Une mission réalisée sur Sage ne se suit que par des tâches cochées par l’étudiant : Peyra ne voit pas ce qui est fait dans Sage.';

    /**
     * @param list<string> $modules MissionModule values as posted
     *
     * @return array<string, string>
     */
    public static function general(string $title, string $statement, array $modules): array
    {
        $errors = [];
        if ('' === $title) {
            $errors['title'] = 'Donnez un titre à la mission.';
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $errors['title'] = \sprintf('Un titre tient en %d caractères.', self::TITLE_MAX);
        }
        if (mb_strlen($statement) > self::STATEMENT_MAX) {
            $errors['statement'] = \sprintf('L’énoncé tient en %d caractères.', self::STATEMENT_MAX);
        }
        $known = array_filter($modules, static fn (string $module): bool => null !== MissionModule::tryFrom($module));
        if ([] === $known) {
            $errors['modules'] = 'Ouvrez au moins un module : le rail de l’étudiant ne montre que ceux-là.';
        } elseif (\count($known) !== \count($modules)) {
            $errors['modules'] = 'Un module coché n’existe pas.';
        }

        return $errors;
    }

    /**
     * Each task has its title; the instruction is optional; what ticks it is one of MissionTaskCheck -
     * the student alone (« Tâche terminée ») on a mission played on Sage.
     * Faults under `task.<i>.title` / `task.<i>.instruction` / `task.<i>.check`, or `tasks`.
     *
     * @param list<array{key?: string, title: string, instruction: string, check?: string}> $tasks
     *
     * @return array<string, string>
     */
    public static function tasks(array $tasks, bool $onSage = false): array
    {
        $errors = [];
        if (\count($tasks) > self::TASKS_MAX) {
            $errors['tasks'] = \sprintf('Une mission compte au plus %d tâches.', self::TASKS_MAX);
        }
        foreach ($tasks as $i => $task) {
            if ('' === $task['title']) {
                $errors['task.'.$i.'.title'] = 'Donnez un intitulé à la tâche, ou retirez-la.';
            } elseif (mb_strlen($task['title']) > self::TASK_TITLE_MAX) {
                $errors['task.'.$i.'.title'] = \sprintf('Un intitulé tient en %d caractères.', self::TASK_TITLE_MAX);
            }
            if (mb_strlen($task['instruction']) > self::TASK_INSTRUCTION_MAX) {
                $errors['task.'.$i.'.instruction'] = \sprintf('Une consigne tient en %d caractères.', self::TASK_INSTRUCTION_MAX);
            }
            if (isset($task['check']) && null === MissionTaskCheck::tryFrom($task['check'])) {
                $errors['task.'.$i.'.check'] = 'Choisissez ce qui coche la tâche.';
            } elseif ($onSage && MissionTaskCheck::Declared->value !== ($task['check'] ?? MissionTaskCheck::Declared->value)) {
                $errors['task.'.$i.'.check'] = self::SAGE_TASKS;
            }
        }

        return $errors;
    }

    /**
     * The customers' answers of Mission › Facture électronique (lot 6, step 6.3j1): each one a buyer's status
     * (204 to 208, 210, 211), for one customer of the template (by code) or for all (empty), a delay in whole
     * days after the deposit (0 to 365), and the number of invoices it answers (empty: all; 1 to 99); a refusal
     * names its motive (the platform's `refusal_reasons`), « En litige » and « Suspendue » say why in a comment,
     * as when the student answers. Faults under `response.<i>.<field>`, or `responses`.
     *
     * @param list<array{customer: string, status: string, reason: string, comment: string, delay: string, count: string}> $responses
     * @param list<string>                                                                                                  $customers the template's customer codes
     * @param list<string>                                                                                                  $reasons   the motives of a refusal
     *
     * @return array<string, string>
     */
    public static function customerResponses(array $responses, array $customers, array $reasons): array
    {
        $errors = [];
        if (\count($responses) > self::RESPONSES_MAX) {
            $errors['responses'] = \sprintf('Une mission programme au plus %d réponses.', self::RESPONSES_MAX);
        }
        foreach ($responses as $i => $response) {
            $at = 'response.'.$i.'.';
            $status = ctype_digit($response['status']) ? LifecycleStatus::tryFrom((int) $response['status']) : null;
            if (null === $status || StatusEmitter::Buyer !== $status->emitter()) {
                $errors[$at.'status'] = 'Choisissez le statut que le client envoie, ou retirez la réponse.';
            }
            if ('' !== $response['customer'] && !\in_array($response['customer'], $customers, true)) {
                $errors[$at.'customer'] = 'Ce client n’est pas dans le dossier modèle.';
            }
            if (LifecycleStatus::Refused === $status && !\in_array($response['reason'], $reasons, true)) {
                $errors[$at.'reason'] = 'Un refus porte son motif, choisi dans la liste de la plateforme.';
            }
            if (\in_array($status, [LifecycleStatus::Disputed, LifecycleStatus::Suspended], true) && '' === $response['comment']) {
                $errors[$at.'comment'] = LifecycleStatus::Disputed === $status ? 'Dites en commentaire ce que le client conteste.' : 'Dites en commentaire quelles pièces le client demande.';
            } elseif (mb_strlen($response['comment']) > self::RESPONSE_COMMENT_MAX) {
                $errors[$at.'comment'] = \sprintf('Un commentaire tient en %d caractères.', self::RESPONSE_COMMENT_MAX);
            }
            if (!ctype_digit($response['delay']) || (int) $response['delay'] > self::RESPONSE_DELAY_MAX) {
                $errors[$at.'delay'] = \sprintf('Le délai se compte en jours après le dépôt, de 0 à %d.', self::RESPONSE_DELAY_MAX);
            }
            if ('' !== $response['count'] && (!ctype_digit($response['count']) || (int) $response['count'] < 1 || (int) $response['count'] > self::RESPONSE_COUNT_MAX)) {
                $errors[$at.'count'] = \sprintf('Laissez vide pour toutes les factures, ou comptez de 1 à %d.', self::RESPONSE_COUNT_MAX);
            }
        }

        return $errors;
    }

    /**
     * @param list<string> $codes the activities ticked
     * @param list<string> $known the référentiel's codes
     *
     * @return array<string, string>
     */
    public static function activities(array $codes, array $known): array
    {
        foreach ($codes as $code) {
            if (!\in_array($code, $known, true)) {
                return ['activities' => \sprintf('L’activité « %s » n’est pas au référentiel.', $code)];
            }
        }

        return [];
    }
}
