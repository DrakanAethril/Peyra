<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/year_missions.yaml` read and checked for its shape (review 3.9): the two missions of
 * lot 3 played on the year's template in development, each with its answer - gestures made through the
 * platform's own doors in the answer key's copy - and its students' plays.
 *
 * @phpstan-import-type TaskRow from DemoMissionFile
 *
 * @phpstan-type DemoYearPlay array{rank: int, gestures: list<string>, declare: list<string>, submit: bool}
 * @phpstan-type DemoYearMission array{title: string, statement: string, dueDays: int, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, answer: list<string>, plays: list<DemoYearPlay>}
 */
final readonly class DemoYearMissionFile
{
    /** The gestures a mission's answer or a play may name, in the order they are made. */
    public const array GESTURES = ['vat', 'dotations', 'inventory', 'corporate_tax', 'validate', 'close'];

    /** @param list<DemoYearMission> $missions */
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
            $where = 'year_missions.yaml : missions['.$index.']';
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
            foreach (\is_array($row['tasks'] ?? null) ? $row['tasks'] : [] as $i => $task) {
                if (!\is_array($task) || null === MissionTaskCheck::tryFrom(self::text($task['check'] ?? null))) {
                    throw new \InvalidArgumentException($where.'.tasks['.$i.'] : une clé, un titre, une consigne et une vérification sont attendus.');
                }
                $tasks[] = ['key' => self::text($task['key'] ?? null), 'title' => self::text($task['title'] ?? null), 'instruction' => self::text($task['instruction'] ?? null), 'check' => self::text($task['check'])];
            }
            $keys = array_column($tasks, 'key');
            $plays = [];
            foreach (\is_array($row['plays'] ?? null) ? $row['plays'] : [] as $i => $play) {
                $rank = \is_array($play) ? ($play['rank'] ?? null) : null;
                if (!\is_array($play) || !\is_int($rank) || $rank < 0) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : un rang est attendu.');
                }
                $declare = self::texts($play['declare'] ?? null);
                if ([] !== array_diff($declare, $keys)) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : « declare » nomme des tâches de la mission.');
                }
                $plays[] = ['rank' => $rank, 'gestures' => self::gestures($play['gestures'] ?? null, $where.'.plays['.$i.']'), 'declare' => $declare, 'submit' => true === ($play['submit'] ?? false)];
            }
            $missions[] = [
                'title' => self::text($row['title']), 'statement' => self::text($row['statement'] ?? null), 'dueDays' => $dueDays, 'level' => $level, 'behaviour' => $behaviour,
                'modules' => $modules, 'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks, 'answer' => self::gestures($row['answer'] ?? null, $where.'.answer'), 'plays' => $plays,
            ];
        }

        return new self($missions);
    }

    /** @return list<string> */
    private static function gestures(mixed $values, string $where): array
    {
        $gestures = self::texts($values);
        if ([] !== array_diff($gestures, self::GESTURES)) {
            throw new \InvalidArgumentException($where.' : des gestes parmi '.implode(', ', self::GESTURES).' sont attendus.');
        }

        return $gestures;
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
