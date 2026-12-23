<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/second_year_missions.yaml` read and checked for its shape (review 5.8): the two
 * missions of lot 5 the second-year class plays in development, each with its answer - a cost study
 * written in the answer key's copy, or the query of each query task, and the gestures (`gestures`, step 9C.9) its entries come from - and its students' plays. A case's mission says
 * which template it is given on (`template`, the first quarter's by default), to which year's classes (`class_level`,
 * the second by default) and what `setup` gestures every dossier gets before it is given (step 9B.9, as
 * DemoYearMissionFile reads them).
 *
 * @phpstan-import-type DemoCostStudy from DemoAnalyticsFile
 * @phpstan-import-type TaskRow from DemoMissionFile
 * @phpstan-import-type TypedGesture from DemoYearMissionFile
 *
 * @phpstan-type DemoPlay array{rank: int, gestures: list<string|TypedGesture>, study: bool, declare: list<string>, queries: array<string, string>, submit: bool}
 * @phpstan-type DemoSecondYearMission array{title: string, statement: string, dueDays: int, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, template: string, classLevel: ClassLevel, setup: list<string|TypedGesture>, answerGestures: list<string|TypedGesture>, costStudy: ?DemoCostStudy, queries: array<string, string>, plays: list<DemoPlay>}
 */
final readonly class DemoSecondYearMissionFile
{
    /** In a play, the query of a task given as this word is the answer's. */
    public const string ANSWER = 'answer';

    /** @param list<DemoSecondYearMission> $missions */
    private function __construct(public array $missions)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['missions'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException($origin.' : une liste « missions » est attendue.');
        }
        $missions = [];
        foreach ($list as $index => $row) {
            $where = 'second_year_missions.yaml : missions['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($where.' : un dictionnaire est attendu.');
            }
            $level = AssistanceLevel::tryFrom(self::text($row['level'] ?? null));
            $behaviour = AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null));
            $dueDays = $row['due_days'] ?? null;
            if (null === $level || null === $behaviour || !\is_int($dueDays) || $dueDays < 1 || '' === self::text($row['title'] ?? null)) {
                throw new \InvalidArgumentException($where.' : un titre, un niveau, un comportement et un délai de rendu en jours sont attendus.');
            }
            $modules = [];
            foreach (self::texts($row['modules'] ?? null) as $module) {
                $modules[] = MissionModule::tryFrom($module) ?? throw new \InvalidArgumentException($where.' : module inconnu : '.$module);
            }
            $tasks = [];
            $queryTasks = [];
            foreach (\is_array($row['tasks'] ?? null) ? $row['tasks'] : [] as $i => $task) {
                if (!\is_array($task) || null === MissionTaskCheck::tryFrom(self::text($task['check'] ?? null))) {
                    throw new \InvalidArgumentException($where.'.tasks['.$i.'] : une clé, un titre, une consigne et une vérification sont attendus.');
                }
                $tasks[] = ['key' => self::text($task['key'] ?? null), 'title' => self::text($task['title'] ?? null), 'instruction' => self::text($task['instruction'] ?? null), 'check' => self::text($task['check'])];
                if (MissionTaskCheck::Query->value === self::text($task['check'])) {
                    $queryTasks[] = self::text($task['key'] ?? null);
                }
            }
            $answer = \is_array($row['answer'] ?? null) ? $row['answer'] : [];
            $study = \is_array($answer['cost_study'] ?? null) ? DemoAnalyticsFile::costStudyOf($answer['cost_study'], $where.'.answer.cost_study') : null;
            $queries = self::queries($answer['queries'] ?? [], $where.'.answer.queries');
            if (array_keys($queries) !== $queryTasks) {
                throw new \InvalidArgumentException($where.' : le corrigé donne une requête par tâche « query », dans leur ordre.');
            }
            $plays = [];
            foreach (\is_array($row['plays'] ?? null) ? $row['plays'] : [] as $i => $play) {
                $rank = \is_array($play) ? ($play['rank'] ?? null) : null;
                if (!\is_array($play) || !\is_int($rank) || $rank < 0) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : un rang est attendu.');
                }
                $played = self::queries($play['queries'] ?? [], $where.'.plays['.$i.'].queries');
                foreach ($played as $key => $text) {
                    if (!\array_key_exists($key, $queries)) {
                        throw new \InvalidArgumentException($where.'.plays['.$i.'] : « '.$key.' » n’est pas une tâche « query ».');
                    }
                    $played[$key] = self::ANSWER === $text ? $queries[$key] : $text;
                }
                $plays[] = ['rank' => $rank, 'gestures' => DemoYearMissionFile::gestures($play['gestures'] ?? null, $where.'.plays['.$i.']'), 'study' => true === ($play['study'] ?? false), 'declare' => self::texts($play['declare'] ?? null), 'queries' => $played, 'submit' => true === ($play['submit'] ?? false)];
            }
            $missions[] = [
                'title' => self::text($row['title']), 'statement' => self::text($row['statement'] ?? null), 'dueDays' => $dueDays, 'level' => $level, 'behaviour' => $behaviour,
                'modules' => $modules, 'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks,
                'template' => DemoYearMissionFile::template($row['template'] ?? 'first', $where), 'classLevel' => DemoYearMissionFile::classLevel($row['class_level'] ?? 'second', $where),
                'setup' => DemoYearMissionFile::gestures($row['setup'] ?? null, $where.'.setup'), 'answerGestures' => DemoYearMissionFile::gestures($answer['gestures'] ?? null, $where.'.answer.gestures'), 'costStudy' => $study, 'queries' => $queries, 'plays' => $plays,
            ];
        }

        return new self($missions);
    }

    /** @return array<string, string> */
    private static function queries(mixed $rows, string $where): array
    {
        if (!\is_array($rows)) {
            throw new \InvalidArgumentException($where.' : un dictionnaire tâche → requête est attendu.');
        }
        $queries = [];
        foreach ($rows as $key => $text) {
            if (!\is_string($key) || '' === self::text($text)) {
                throw new \InvalidArgumentException($where.' : une requête par clé de tâche est attendue.');
            }
            $queries[$key] = self::text($text);
        }

        return $queries;
    }

    /** @return list<string> */
    private static function texts(mixed $values): array
    {
        return array_values(array_map(self::text(...), \is_array($values) ? $values : []));
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
