<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\SqlLab\SqlQuery;
use App\Enum\Audit\AuditAction;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\DossierClock;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\CurrentMission;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the saved queries (Requêteur SQL › Mes requêtes, step 5.6): a query is saved
 * with its title, its text and the result the browser printed for it - its text is kept, never run
 * here -, and may be joined to a query task of the mission the dossier is played in (a student's
 * copy, or the teacher's answer key copy, where it becomes the reference). A task holds one query:
 * joining another takes it from the previous one. Called in the dossier's context.
 */
final readonly class SqlQueries
{
    public const int MAX_TEXT = 20000;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SqlQueryRepository $queries,
        private CurrentMission $currentMission,
        private AnswerKeyStatus $answerKeyStatus,
        private DossierClock $clock,
        private AuditTrail $auditTrail,
    ) {
    }

    /**
     * The mission's tasks a query is joined to, in their order: the mission the dossier plays, or
     * the one whose answer key it is.
     *
     * @return list<array{key: string, title: string, rank: int}>
     */
    public function queryTasks(Dossier $dossier): array
    {
        $mission = $this->currentMission->of($dossier) ?? $this->answerKeyStatus->missionOf($dossier);
        $tasks = [];
        foreach ($mission?->getTasks() ?? [] as $rank => $task) {
            if (MissionTaskCheck::Query->value === $task['check']) {
                $tasks[] = ['key' => $task['key'], 'title' => $task['title'], 'rank' => $rank + 1];
            }
        }

        return $tasks;
    }

    /**
     * Saves a new query, or rewrites one, with its result; `taskKey` joins it to a task ('' joins it
     * to none).
     *
     * @param array<array-key, mixed> $result SqlResult::toArray()
     *
     * @return array{query: ?SqlQuery, errors: array<string, string>}
     */
    public function save(Dossier $dossier, ?SqlQuery $query, string $title, string $text, array $result, string $taskKey, User|string $actor): array
    {
        $errors = [];
        $title = trim($title);
        if ('' === $title) {
            $errors['title'] = 'Donnez un titre à la requête.';
        } elseif (mb_strlen($title) > 120) {
            $errors['title'] = 'Le titre tient en 120 caractères.';
        }
        if ('' === trim($text)) {
            $errors['sql'] = 'La requête est vide.';
        } elseif (mb_strlen($text) > self::MAX_TEXT) {
            $errors['sql'] = \sprintf('Une requête tient en %d caractères.', self::MAX_TEXT);
        }
        $read = null;
        try {
            $read = SqlResult::fromArray($result);
        } catch (SqlQueryFailed $failed) {
            $errors['result'] = $failed->getMessage();
        }
        $task = null;
        if ('' !== $taskKey) {
            foreach ($this->queryTasks($dossier) as $candidate) {
                $task = $candidate['key'] === $taskKey ? $candidate : $task;
            }
            if (null === $task) {
                $errors['task'] = 'Cette tâche n’appelle pas de requête dans la mission du dossier.';
            }
        }
        if ([] !== $errors || null === $read) {
            return ['query' => null, 'errors' => $errors];
        }

        $today = $this->clock->today();
        if (null === $query) {
            $query = new SqlQuery($dossier, $title, $text, $read, $today);
            $this->entityManager->persist($query);
        } else {
            $query->rewrite($title, $text, $read, $today);
        }
        if (null !== $task) {
            foreach ($this->queries->findAllJoined() as $other) {
                if ($other !== $query && $other->getTaskKey() === $task['key']) {
                    $other->joinTask(null);
                }
            }
        }
        $query->joinTask($task['key'] ?? null);
        $this->auditTrail->inDossier($dossier, AuditAction::SqlQuerySaved, $actor, mb_substr(\sprintf('Requête « %s » enregistrée (%d ligne%s)%s', $title, \count($read->rows), \count($read->rows) > 1 ? 's' : '', null === $task ? '' : \sprintf(', jointe à la tâche %d de la mission', $task['rank'])), 0, 255), [
            'title' => $title,
            'rows' => \count($read->rows),
            'task' => $task['key'] ?? null,
        ]);
        $this->entityManager->flush();

        return ['query' => $query, 'errors' => []];
    }
}
