<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Payroll\SocialFilingNature;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Filing\EventDraft;
use App\Service\Payroll\Payslip\PublicHolidayMonth;
use App\Service\Shared\DateValue;
use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/payroll_missions.yaml` read and checked for its shape (step 9A.14): the payroll missions installed on
 * a template of the demonstration, each dated - the day the answer key's copy and the distribution's dossiers are moved
 * to -, with its answer and its students' plays as gestures that carry their data, played through the payroll's own
 * doors (DemoPayrollMissions):
 *
 * - `hire`: one employee as employees.yaml writes them (DemoEmployeeFile::drafts()), through the fiche;
 * - `terms`: a later row of an employee's conditions, as year.yaml's `terms` writes it (`number`, `from`, `salary`, and the
 *   `level` or `classification` when they change), saved on the fiche from that day;
 * - `exit`: an employee's end of contract as the « Fin de contrat » tab takes it (`number`, `reason`, `notified_on`,
 *   `exit_on`, `ground`, `notice_waived_from`, `pension_entitled`);
 * - `payroll_month`: the month of pay open (`month`, checked), the « Éléments du mois » card of each payslip as typed,
 *   by registration number (`quantity`, `amount`, `rate` by rubrique; `paid_leave`, `compensatory_leave`, `severance`,
 *   `unpaid_days`, `sick_leave`, `public_holidays` by day (step 9D.4); `removed`: the rubriques taken off by hand; `forced`: a line forced by hand, by rubrique,
 *   `{base, rate, amount}` as the line prints them - a student's mistake, step 9B.8), every payslip of the month calculated and
 *   validated, the month closed, and its entry passed unless `post: false`; `propose`: the registration numbers whose
 *   « Proposer le maintien » is pressed on the « Absences » card after the card is typed (step 9A.15);
 * - `nir`: the number an employee's fiche lacked, completed there (`number`, `nir`);
 * - `dsn`: the DSN of a month filed on the simulated social portal (`month`; step 13.6);
 * - `event`: an event reported there, its dates as the form takes them (`nature`: sick_leave, return or contract_end;
 *   `number`; `first_day`, `last_worked_on`, `worked_on_first_day`, `expected_end`, `noticed_on`; `return_on`; `interview_on`,
 *   `ended_by`);
 * - `replace`: one of those two, « annule et remplace » of the one in force (`{dsn: …}` or `{event: …}`).
 * A filing the portal rejects is a refusal, unless its gesture says `rejected: true` - a play that shows one, its assistance
 * level keeping it. These four are not `peyra-dossier/1`'s (BuildGestureKind).
 *
 * A mission may carry a `class_level` (`first`, the default, or `second`: the classes app:dev:dossiers gives it to),
 * a `key` (what DemoPayrollMissions::give() is asked for, one distribution each) and a `setup`:
 * gestures played before it is given - in its answer key's copy, rebased, and in every dossier of its distribution - so
 * that what the mission is about starts where its statement says (the months of pay before the one it is about).
 *
 * A fault of shape names its key; the values typed are checked when played, by the card's own rules.
 *
 * @phpstan-import-type TaskRow from DemoMissionFile
 *
 * @phpstan-type PayrollHire array{kind: 'hire', drafts: list<EmployeeDraft>}
 * @phpstan-type PayrollTerms array{kind: 'terms', number: string, from: \DateTimeImmutable, salary: Money, level: ?string, classification: ?string}
 * @phpstan-type PayrollExit array{kind: 'exit', number: string, draft: ExitDraft}
 * @phpstan-type PayrollMonth array{kind: 'payroll_month', month: \DateTimeImmutable, typed: array<string, array<string, string>>, removed: array<string, list<string>>, forced: array<string, array<string, PayslipForcing>>, propose: list<string>, post: bool}
 * @phpstan-type PayrollNir array{kind: 'nir', number: string, nir: string}
 * @phpstan-type PayrollDsn array{kind: 'dsn', month: \DateTimeImmutable, replaces: bool, rejected: bool}
 * @phpstan-type PayrollEvent array{kind: 'event', draft: EventDraft, replaces: bool, rejected: bool}
 * @phpstan-type PayrollGesture PayrollHire|PayrollTerms|PayrollExit|PayrollMonth|PayrollNir|PayrollDsn|PayrollEvent
 * @phpstan-type DemoPayrollPlay array{rank: int, gestures: list<PayrollGesture>, declare: list<string>, submit: bool}
 * @phpstan-type DemoPayrollMission array{key: string, classLevel: ClassLevel, title: string, statement: string, date: \DateTimeImmutable, dueDays: int, level: AssistanceLevel, behaviour: AccountingBehaviour, modules: list<MissionModule>, activities: list<string>, tasks: list<TaskRow>, setup: list<PayrollGesture>, answer: list<PayrollGesture>, plays: list<DemoPayrollPlay>}
 */
final readonly class DemoPayrollMissionFile
{
    public const array GESTURES = ['hire', 'terms', 'exit', 'payroll_month', 'nir', 'dsn', 'event', 'replace'];

    /** The card's rubrique fields, by the kind its field key starts with (PayslipElementField). */
    private const array FIELD_KINDS = ['quantity', 'amount', 'rate'];

    /** The card's groups of figures: YAML key, field prefix, YAML part → field part (PayslipElementsRules). */
    private const array GROUPS = [
        'paid_leave' => ['paidLeave', ['hours' => 'hours', 'days_taken' => 'daysTaken', 'days_acquired' => 'daysAcquired', 'reference_gross' => 'referenceGross']],
        'compensatory_leave' => ['compensatoryLeave', ['hours' => 'hours', 'days_taken' => 'daysTaken', 'days_acquired' => 'daysAcquired', 'reference_gross' => 'referenceGross']],
        'severance' => ['severance', ['reference_salary' => 'referenceSalary', 'conventional_reference' => 'conventionalReference', 'agreed' => 'agreed', 'previous_year_gross' => 'previousYearGross']],
        'sick_leave' => ['sickLeave', ['from' => 'from', 'to' => 'to', 'nature' => 'nature']],
    ];

    /** The public holidays of the month (step 9D.4): a table by day, each a value of PublicHolidayEntry. */
    private const string PUBLIC_HOLIDAYS = 'public_holidays';

    private const array EXIT = ['reason' => 'reason', 'notified_on' => 'notifiedOn', 'exit_on' => 'exitOn', 'ground' => 'ground', 'notice_waived_from' => 'noticeWaivedFrom'];

    /** An event's dates and answers: YAML key → the form's field (EventDraft::FIELDS). */
    private const array EVENT = ['first_day' => 'firstDay', 'last_worked_on' => 'lastWorkedOn', 'worked_on_first_day' => 'workedOnFirstDay', 'expected_end' => 'expectedEnd', 'noticed_on' => 'noticedOn', 'return_on' => 'returnOn', 'interview_on' => 'interviewOn', 'ended_by' => 'endedBy'];

    /** @param list<DemoPayrollMission> $missions */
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
            $where = 'payroll_missions.yaml : missions['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($where.' : un dictionnaire est attendu.');
            }
            $level = AssistanceLevel::tryFrom(self::text($row['level'] ?? null));
            $behaviour = AccountingBehaviour::tryFrom(self::text($row['behaviour'] ?? null));
            $dueDays = $row['due_days'] ?? null;
            if (null === $level || null === $behaviour || !\is_int($dueDays) || $dueDays < 1 || '' === self::text($row['title'] ?? null)) {
                throw new \InvalidArgumentException($where.' : un titre, un niveau, un comportement et un délai de rendu en jours sont attendus.');
            }
            $date = DateValue::parse(self::text($row['date'] ?? null)) ?? throw new \InvalidArgumentException($where.'.date : la date du dossier de la mission (« 2026-04-30 ») est attendue.');
            $classLevel = match (self::text($row['class_level'] ?? 'first')) {
                'first' => ClassLevel::First,
                'second' => ClassLevel::Second,
                default => throw new \InvalidArgumentException($where.'.class_level : « first » ou « second » est attendu.'),
            };
            $modules = [];
            foreach (self::texts($row['modules'] ?? null) as $module) {
                $modules[] = MissionModule::tryFrom($module) ?? throw new \InvalidArgumentException($where.'.modules : module inconnu : '.$module);
            }
            $tasks = [];
            foreach (\is_array($row['tasks'] ?? null) ? $row['tasks'] : [] as $i => $task) {
                if (!\is_array($task) || '' === self::text($task['key'] ?? null) || null === MissionTaskCheck::tryFrom(self::text($task['check'] ?? null))) {
                    throw new \InvalidArgumentException($where.'.tasks['.$i.'] : une clé, un titre, une consigne et une vérification sont attendus.');
                }
                $tasks[] = ['key' => self::text($task['key']), 'title' => self::text($task['title'] ?? null), 'instruction' => self::text($task['instruction'] ?? null), 'check' => self::text($task['check'])];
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
                    throw new \InvalidArgumentException($where.'.plays['.$i.'].declare : des tâches de la mission sont attendues.');
                }
                $plays[] = ['rank' => $rank, 'gestures' => self::gestures($play['gestures'] ?? null, $behaviour, $where.'.plays['.$i.'].gestures'), 'declare' => $declare, 'submit' => true === ($play['submit'] ?? false)];
            }
            $missions[] = [
                'key' => self::text($row['key'] ?? null), 'classLevel' => $classLevel, 'title' => self::text($row['title']), 'statement' => self::text($row['statement'] ?? null), 'date' => $date, 'dueDays' => $dueDays, 'level' => $level, 'behaviour' => $behaviour,
                'modules' => $modules, 'activities' => self::texts($row['activities'] ?? null), 'tasks' => $tasks, 'setup' => self::gestures($row['setup'] ?? [], $behaviour, $where.'.setup'), 'answer' => self::gestures($row['answer'] ?? null, $behaviour, $where.'.answer'), 'plays' => $plays,
            ];
        }

        return new self($missions);
    }

    /** @return list<PayrollGesture> */
    private static function gestures(mixed $values, AccountingBehaviour $behaviour, string $where): array
    {
        if (!\is_array($values) || !array_is_list($values)) {
            throw new \InvalidArgumentException($where.' : une liste de gestes est attendue.');
        }
        $gestures = [];
        foreach ($values as $i => $gesture) {
            $at = $where.'['.$i.']';
            $kind = \is_array($gesture) && 1 === \count($gesture) ? array_key_first($gesture) : null;
            if (!\is_array($gesture) || !\in_array($kind, self::GESTURES, true)) {
                throw new \InvalidArgumentException($at.' : un geste parmi '.implode(', ', self::GESTURES).' est attendu, seul dans son dictionnaire.');
            }
            $gestures[] = self::gesture($kind, $gesture[$kind], $behaviour, $at.'.'.$kind);
        }

        return $gestures;
    }

    /**
     * One payroll gesture's data, its kind one of GESTURES (also a construction's, conception § 17.3.5: a chunk `paie`'s
     * hires, terms, exits and months, and a mission's gestures of `peyra-dossier/1`). A fault of shape names `$where`.
     *
     * @return PayrollGesture
     */
    public static function gesture(string $kind, mixed $values, AccountingBehaviour $behaviour, string $where): array
    {
        return match ($kind) {
            'hire' => ['kind' => 'hire', 'drafts' => DemoEmployeeFile::drafts($values, $where)],
            'terms' => self::terms($values, $where),
            'exit' => self::exit($values, $where),
            'payroll_month' => self::month($values, $behaviour, $where),
            'nir' => self::nir($values, $where),
            'dsn' => self::dsn($values, $where),
            'event' => self::event($values, $where),
            'replace' => self::replacement($values, $where),
            default => throw new \InvalidArgumentException($where.' : un geste parmi '.implode(', ', self::GESTURES).' est attendu.'),
        };
    }

    /** @return PayrollTerms */
    private static function terms(mixed $values, string $where): array
    {
        $number = \is_array($values) ? self::text($values['number'] ?? null) : '';
        $from = \is_array($values) ? DateValue::parse(self::text($values['from'] ?? null)) : null;
        $salary = \is_array($values) ? self::text($values['salary'] ?? null) : '';
        if ('' === $number || null === $from || 1 !== preg_match('/^\d+\.\d{2}$/', $salary)) {
            throw new \InvalidArgumentException($where.' : {number, from, salary} est attendu (le salaire entre guillemets, « 1872.00 »).');
        }
        $level = self::text($values['level'] ?? null);
        $classification = self::text($values['classification'] ?? null);

        return ['kind' => 'terms', 'number' => $number, 'from' => $from, 'salary' => Money::euros($salary), 'level' => '' === $level ? null : $level, 'classification' => '' === $classification ? null : $classification];
    }

    /** @return PayrollExit */
    private static function exit(mixed $values, string $where): array
    {
        if (!\is_array($values) || '' === self::text($values['number'] ?? null)) {
            throw new \InvalidArgumentException($where.'.number : le matricule du salarié est attendu.');
        }
        $draft = new ExitDraft();
        foreach ($values as $key => $value) {
            if ('number' === $key) {
                continue;
            }
            if ('pension_entitled' === $key && \is_bool($value)) {
                $draft->pensionEntitled = $value;
                continue;
            }
            if (!\is_string($key) || !isset(self::EXIT[$key]) || !\is_string($value)) {
                throw new \InvalidArgumentException(\sprintf('%s.%s : clé inconnue ou valeur qui n’est pas un texte.', $where, \is_string($key) ? $key : (string) json_encode($key)));
            }
            $draft->{self::EXIT[$key]} = $value;
        }

        return ['kind' => 'exit', 'number' => self::text($values['number']), 'draft' => $draft];
    }

    /** @return PayrollNir */
    private static function nir(mixed $values, string $where): array
    {
        $number = \is_array($values) ? self::text($values['number'] ?? null) : '';
        $nir = \is_array($values) ? ($values['nir'] ?? null) : null;
        if (!\is_array($values) || 2 !== \count($values) || '' === $number || !\is_string($nir) || '' === trim($nir)) {
            throw new \InvalidArgumentException($where.' : {number, nir} est attendu (le numéro de sécurité sociale entre guillemets).');
        }

        return ['kind' => 'nir', 'number' => $number, 'nir' => trim($nir)];
    }

    /** @return PayrollDsn */
    private static function dsn(mixed $values, string $where): array
    {
        $month = \is_array($values) ? DateValue::parse(self::text($values['month'] ?? null).'-01') : null;
        if (!\is_array($values) || null === $month || [] !== array_diff(array_map(strval(...), array_keys($values)), ['month', 'rejected'])) {
            throw new \InvalidArgumentException($where.' : {month} est attendu (« 2026-08 »), et « rejected: true » si le portail la rejette.');
        }

        return ['kind' => 'dsn', 'month' => $month, 'replaces' => false, 'rejected' => true === ($values['rejected'] ?? false)];
    }

    /** @return PayrollEvent */
    private static function event(mixed $values, string $where): array
    {
        $nature = \is_array($values) ? SocialFilingNature::tryFrom(self::text($values['nature'] ?? null)) : null;
        if (!\is_array($values) || null === $nature || SocialFilingNature::Monthly === $nature || '' === self::text($values['number'] ?? null)) {
            throw new \InvalidArgumentException($where.' : une nature (sick_leave, return ou contract_end) et le matricule du salarié sont attendus.');
        }
        $draft = new EventDraft($nature, self::text($values['number']));
        foreach (array_diff_key($values, ['nature' => true, 'number' => true, 'rejected' => true]) as $key => $value) {
            $field = self::EVENT[$key] ?? null;
            if (null === $field || !\in_array($field, EventDraft::FIELDS[$nature->value], true) || !(\is_string($value) || 'workedOnFirstDay' === $field && \is_bool($value))) {
                throw new \InvalidArgumentException($where.'.'.$key.' : clé inconnue pour ce signalement, ou valeur qui n’est pas un texte.');
            }
            $draft->values[$field] = \is_bool($value) ? ($value ? '1' : '') : $value;
        }

        return ['kind' => 'event', 'draft' => $draft, 'replaces' => false, 'rejected' => true === ($values['rejected'] ?? false)];
    }

    /** @return PayrollDsn|PayrollEvent */
    private static function replacement(mixed $values, string $where): array
    {
        $kind = \is_array($values) && 1 === \count($values) ? array_key_first($values) : null;

        return match (true) {
            \is_array($values) && 'dsn' === $kind => ['replaces' => true] + self::dsn($values['dsn'], $where.'.dsn'),
            \is_array($values) && 'event' === $kind => ['replaces' => true] + self::event($values['event'], $where.'.event'),
            default => throw new \InvalidArgumentException($where.' : « dsn » ou « event », seul dans son dictionnaire, est attendu.'),
        };
    }

    /** @return PayrollMonth */
    private static function month(mixed $values, AccountingBehaviour $behaviour, string $where): array
    {
        $month = \is_array($values) ? DateValue::parse(self::text($values['month'] ?? null).'-01') : null;
        if (!\is_array($values) || null === $month) {
            throw new \InvalidArgumentException($where.'.month : le mois de paie (« 2026-04 ») est attendu.');
        }
        $unknown = array_diff(array_map('strval', array_keys($values)), ['month', 'elements', 'propose', 'post']);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException($where.'.'.reset($unknown).' : clé inconnue.');
        }
        $post = $values['post'] ?? true;
        if (!\is_bool($post)) {
            throw new \InvalidArgumentException($where.'.post : vrai ou faux est attendu.');
        }
        if ($post && AccountingBehaviour::LetEnter === $behaviour) {
            throw new \InvalidArgumentException($where.'.post : sous « Laisser saisir », l’écriture de paie se saisit à la main ; écrivez « post: false ».');
        }
        $propose = $values['propose'] ?? [];
        if (!\is_array($propose) || !array_is_list($propose) || [] !== array_filter($propose, static fn (mixed $number): bool => !\is_string($number))) {
            throw new \InvalidArgumentException($where.'.propose : une liste de matricules est attendue.');
        }
        $byEmployee = $values['elements'] ?? [];
        if (!\is_array($byEmployee)) {
            throw new \InvalidArgumentException($where.'.elements : une table par matricule est attendue.');
        }
        $typed = [];
        $removed = [];
        $forced = [];
        foreach ($byEmployee as $number => $card) {
            $at = $where.'.elements.'.$number;
            if (!\is_array($card)) {
                throw new \InvalidArgumentException($at.' : un dictionnaire est attendu.');
            }
            $typed[(string) $number] = [];
            foreach ($card as $key => $value) {
                $key = (string) $key;
                if (\in_array($key, self::FIELD_KINDS, true)) {
                    foreach (self::map($value, $at.'.'.$key) as $code => $text) {
                        $typed[(string) $number][$key.'.'.$code] = $text;
                    }
                } elseif (isset(self::GROUPS[$key])) {
                    [$prefix, $parts] = self::GROUPS[$key];
                    foreach (self::map($value, $at.'.'.$key) as $part => $text) {
                        $typed[(string) $number][$prefix.'.'.($parts[$part] ?? throw new \InvalidArgumentException($at.'.'.$key.'.'.$part.' : clé inconnue.'))] = $text;
                    }
                } elseif (self::PUBLIC_HOLIDAYS === $key) {
                    foreach (self::map($value, $at.'.'.$key) as $day => $choice) {
                        $typed[(string) $number][PublicHolidayMonth::KEY.$day] = $choice;
                    }
                } elseif ('unpaid_days' === $key && \is_string($value)) {
                    $typed[(string) $number]['unpaidDays'] = $value;
                } elseif ('removed' === $key && \is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $code): bool => !\is_string($code))) {
                    $removed[(string) $number] = array_values(array_filter($value, 'is_string'));
                } elseif ('forced' === $key) {
                    $forced[(string) $number] = self::forced($value, $at.'.'.$key);
                } else {
                    throw new \InvalidArgumentException($at.'.'.$key.' : clé inconnue ou valeur mal formée.');
                }
            }
        }

        return ['kind' => 'payroll_month', 'month' => $month, 'typed' => $typed, 'removed' => $removed, 'forced' => $forced, 'propose' => array_values(array_filter($propose, 'is_string')), 'post' => $post];
    }

    /**
     * Lines forced by hand on a payslip, by rubrique code.
     *
     * @return array<string, PayslipForcing>
     */
    private static function forced(mixed $values, string $where): array
    {
        $fields = ['base' => 'base', 'rate' => 'employeeRate', 'amount' => 'employeeAmount'];
        $forced = [];
        foreach (\is_array($values) ? $values : throw new \InvalidArgumentException($where.' : une table par rubrique est attendue.') as $code => $line) {
            $data = [];
            foreach (self::map($line, $where.'.'.$code) as $key => $text) {
                if (!isset($fields[$key]) || 1 !== preg_match('/^\d+(\.\d+)?$/', $text)) {
                    throw new \InvalidArgumentException($where.'.'.$code.'.'.$key.' : « base », « rate » ou « amount », un nombre sans signe, est attendu.');
                }
                $data[$fields[$key]] = $text;
            }
            $forced[(string) $code] = PayslipForcing::fromArray($data);
        }

        return $forced;
    }

    /** @return array<string, string> a table of texts, as typed in the card */
    private static function map(mixed $values, string $where): array
    {
        if (!\is_array($values)) {
            throw new \InvalidArgumentException($where.' : une table est attendue.');
        }
        $read = [];
        foreach ($values as $key => $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException($where.'.'.$key.' : une valeur écrite en texte est attendue (« 16 », « 322.50 »).');
            }
            $read[(string) $key] = $value;
        }

        return $read;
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
