<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/exams.yaml` read and checked whole (lot 6, step 6.5a): the two mock exams the
 * second-year class sits in development - each subject a mission with its answer (statement lines
 * entered, DemoYearMissions' gestures, the query of each query task) and the session prepared on it:
 * its settings, and for an exam already given its start, its candidates' presence, a cut and its time
 * given back, their plays. Nothing is read from the file a second time.
 *
 * @phpstan-import-type TaskRow from DemoMissionFile
 *
 * @phpstan-type DemoBankLine array{label: string, account: string, vatRate: ?string, text: string}
 * @phpstan-type DemoExamPlay array{rank: int, at: int, bank: bool, queries: array<string, string>, saved: array<string, string>, submit: ?int}
 * @phpstan-type DemoExamCut array{login: string, at: int, minutes: int, given: int, reason: string}
 * @phpstan-type DemoExamMission array{title: string, statement: string, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, bank: list<DemoBankLine>, gestures: list<string>, queries: array<string, string>}
 * @phpstan-type DemoExamSession array{kind: string, title: string, duration: int, time: string, level: string, behaviour: string, documents: string, productions: list<string>, started: ?int, extraTime: array<string, int>, cut: ?DemoExamCut, plays: list<DemoExamPlay>}
 * @phpstan-type DemoExam array{key: string, template: string, mission: DemoExamMission, session: DemoExamSession}
 */
final readonly class DemoExamFile
{
    /** The two templates of the demonstration a subject may be written on. */
    public const array TEMPLATES = ['quarter', 'year'];

    /** The gestures of DemoYearMissions an answer may make, after its statement lines. */
    public const array GESTURES = ['vat', 'validate'];

    /** In a play, the query of a task given as this word is the answer's. */
    public const string ANSWER = 'answer';

    /** @param list<DemoExam> $exams */
    private function __construct(public int $presenceSeconds, public array $exams)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['exams'] ?? null) : null;
        $presence = \is_array($data) ? ($data['presence_seconds'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list) || !\is_int($presence) || $presence < 30 || $presence > 85) {
            throw new \InvalidArgumentException($origin.' : une liste « exams » et « presence_seconds » (de 30 à 85 : une page relue toutes les 30 secondes, absente après 90) sont attendus.');
        }
        $exams = [];
        $keys = [];
        foreach ($list as $index => $row) {
            $where = 'exams.yaml : exams['.$index.']';
            if (!\is_array($row) || !\is_array($row['mission'] ?? null) || !\is_array($row['session'] ?? null)) {
                throw new \InvalidArgumentException($where.' : un dictionnaire avec « mission » et « session » est attendu.');
            }
            $key = self::text($row['key'] ?? null);
            $template = self::text($row['template'] ?? null);
            if ('' === $key || isset($keys[$key]) || !\in_array($template, self::TEMPLATES, true)) {
                throw new \InvalidArgumentException($where.' : une clé unique et un modèle (« quarter » ou « year ») sont attendus.');
            }
            $keys[$key] = true;
            $mission = self::mission($row['mission'], $where.'.mission');
            $exams[] = ['key' => $key, 'template' => $template, 'mission' => $mission, 'session' => self::session($row['session'], $mission, $where.'.session')];
        }

        return new self($presence, $exams);
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return DemoExamMission
     */
    private static function mission(array $row, string $where): array
    {
        $level = AssistanceLevel::tryFrom(self::text($row['level'] ?? null));
        $behaviour = AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null));
        if (null === $level || null === $behaviour || '' === self::text($row['title'] ?? null) || '' === self::text($row['statement'] ?? null)) {
            throw new \InvalidArgumentException($where.' : un titre, un énoncé, un niveau et un comportement sont attendus.');
        }
        $modules = [];
        foreach (self::texts($row['modules'] ?? null) as $module) {
            $modules[] = MissionModule::tryFrom($module) ?? throw new \InvalidArgumentException($where.' : module inconnu : '.$module);
        }
        $tasks = [];
        $queryTasks = [];
        foreach (\is_array($row['tasks'] ?? null) ? $row['tasks'] : [] as $i => $task) {
            if (!\is_array($task) || null === MissionTaskCheck::tryFrom(self::text($task['check'] ?? null)) || '' === self::text($task['key'] ?? null) || '' === self::text($task['title'] ?? null)) {
                throw new \InvalidArgumentException($where.'.tasks['.$i.'] : une clé, un titre, une consigne et une vérification sont attendus.');
            }
            $tasks[] = ['key' => self::text($task['key']), 'title' => self::text($task['title']), 'instruction' => self::text($task['instruction'] ?? null), 'check' => self::text($task['check'])];
            if (MissionTaskCheck::Query->value === self::text($task['check'])) {
                $queryTasks[] = self::text($task['key']);
            }
        }
        if ([] === $tasks) {
            throw new \InvalidArgumentException($where.' : un sujet a ses tâches.');
        }
        $answer = \is_array($row['answer'] ?? null) ? $row['answer'] : [];
        $bank = [];
        foreach (\is_array($answer['bank'] ?? null) ? $answer['bank'] : [] as $i => $line) {
            if (!\is_array($line) || '' === self::text($line['label'] ?? null) || '' === self::text($line['account'] ?? null)) {
                throw new \InvalidArgumentException($where.'.answer.bank['.$i.'] : le libellé de la ligne du relevé et le compte sont attendus.');
            }
            $rate = self::text($line['vat_rate'] ?? null);
            $bank[] = ['label' => self::text($line['label']), 'account' => self::text($line['account']), 'vatRate' => '' === $rate ? null : $rate, 'text' => self::text($line['text'] ?? null)];
        }
        $gestures = self::texts($answer['gestures'] ?? null);
        foreach ($gestures as $gesture) {
            if (!\in_array($gesture, self::GESTURES, true)) {
                throw new \InvalidArgumentException($where.'.answer.gestures : geste inconnu : '.$gesture);
            }
        }
        $queries = self::queries($answer['queries'] ?? [], $where.'.answer.queries');
        if (array_keys($queries) !== $queryTasks) {
            throw new \InvalidArgumentException($where.' : le corrigé donne une requête par tâche « query », dans leur ordre.');
        }

        return [
            'title' => self::text($row['title']), 'statement' => self::text($row['statement']), 'level' => $level, 'behaviour' => $behaviour, 'modules' => $modules,
            'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks, 'bank' => $bank, 'gestures' => $gestures, 'queries' => $queries,
        ];
    }

    /**
     * @param array<array-key, mixed> $row
     * @param DemoExamMission         $mission
     *
     * @return DemoExamSession
     */
    private static function session(array $row, array $mission, string $where): array
    {
        $duration = $row['duration'] ?? null;
        $time = self::text($row['time'] ?? null);
        $started = $row['started'] ?? null;
        if (null === ExamKind::tryFrom(self::text($row['kind'] ?? null)) || '' === self::text($row['title'] ?? null) || !\is_int($duration) || $duration < 5 || $duration > 600 || (null === $started && 1 !== preg_match('/^\d{2}:\d{2}$/', $time))) {
            throw new \InvalidArgumentException($where.' : un type, un intitulé, une durée de 5 à 600 minutes et, pour une épreuve pas encore démarrée, une heure prévue (« 14:00 ») sont attendus.');
        }
        if (null === AssistanceLevel::tryFrom(self::text($row['level'] ?? null)) || null === AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null))) {
            throw new \InvalidArgumentException($where.' : un niveau et un comportement sont attendus.');
        }
        $productions = self::texts($row['productions'] ?? null);
        foreach ($productions as $production) {
            if (null === ExamProduction::tryFrom($production)) {
                throw new \InvalidArgumentException($where.'.productions : production inconnue : '.$production);
            }
        }
        if (null !== $started && (!\is_int($started) || $started <= 0)) {
            throw new \InvalidArgumentException($where.'.started : des minutes avant l’installation sont attendues.');
        }
        $extraTime = [];
        foreach (\is_array($row['extra_time'] ?? null) ? $row['extra_time'] : [] as $login => $percent) {
            if (!\is_string($login) || !\is_int($percent) || $percent < 1 || $percent > 100) {
                throw new \InvalidArgumentException($where.'.extra_time : un pourcentage de 1 à 100 par identifiant est attendu.');
            }
            $extraTime[$login] = $percent;
        }
        $cut = null;
        $plays = [];
        if (null === $started && (isset($row['cut']) || isset($row['plays']))) {
            throw new \InvalidArgumentException($where.' : une coupure ou des gestes demandent une épreuve démarrée (« started »).');
        }
        if (\is_array($row['cut'] ?? null)) {
            $c = $row['cut'];
            $at = $c['at'] ?? null;
            $minutes = $c['minutes'] ?? null;
            $given = $c['given'] ?? null;
            if ('' === self::text($c['login'] ?? null) || !\is_int($at) || !\is_int($minutes) || !\is_int($given) || $at < 1 || $minutes < 2 || $given < 1 || $given > $minutes + 1 || $at + $minutes + 1 >= $duration || '' === self::text($c['reason'] ?? null)) {
                throw new \InvalidArgumentException($where.'.cut : un identifiant, l’instant et la durée de la coupure (plus de 90 secondes), les minutes rendues et leur motif, avant la fin, sont attendus.');
            }
            $cut = ['login' => self::text($c['login']), 'at' => $at, 'minutes' => $minutes, 'given' => $given, 'reason' => self::text($c['reason'])];
        }
        foreach (\is_array($row['plays'] ?? null) ? $row['plays'] : [] as $i => $play) {
            $rank = \is_array($play) ? ($play['rank'] ?? null) : null;
            $at = \is_array($play) ? ($play['at'] ?? null) : null;
            $submit = \is_array($play) ? ($play['submit'] ?? null) : null;
            if (!\is_array($play) || !\is_int($rank) || $rank < 0 || !\is_int($at) || $at < 1 || $at >= $duration || (null !== $submit && (!\is_int($submit) || $submit <= $at || $submit >= $duration))) {
                throw new \InvalidArgumentException($where.'.plays['.$i.'] : un rang, un instant pendant l’épreuve et, s’il rend, un rendu après ses gestes et avant la fin sont attendus.');
            }
            $queries = self::queries($play['queries'] ?? [], $where.'.plays['.$i.'].queries');
            foreach ($queries as $key => $text) {
                if (!\array_key_exists($key, $mission['queries'])) {
                    throw new \InvalidArgumentException($where.'.plays['.$i.'] : « '.$key.' » n’est pas une tâche « query ».');
                }
                $queries[$key] = self::ANSWER === $text ? $mission['queries'][$key] : $text;
            }
            $plays[] = ['rank' => $rank, 'at' => $at, 'bank' => true === ($play['bank'] ?? false), 'queries' => $queries, 'saved' => self::queries($play['saved'] ?? [], $where.'.plays['.$i.'].saved'), 'submit' => $submit];
        }

        return [
            'kind' => self::text($row['kind']), 'title' => self::text($row['title']), 'duration' => $duration, 'time' => $time, 'level' => self::text($row['level']),
            'behaviour' => self::text($row['behaviour']), 'documents' => self::text($row['documents'] ?? null), 'productions' => $productions, 'started' => $started,
            'extraTime' => $extraTime, 'cut' => $cut, 'plays' => $plays,
        ];
    }

    /** @return array<string, string> */
    private static function queries(mixed $rows, string $where): array
    {
        if (!\is_array($rows)) {
            throw new \InvalidArgumentException($where.' : un dictionnaire clé → requête est attendu.');
        }
        $queries = [];
        foreach ($rows as $key => $text) {
            if (!\is_string($key) || '' === self::text($text)) {
                throw new \InvalidArgumentException($where.' : une requête par clé est attendue.');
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
