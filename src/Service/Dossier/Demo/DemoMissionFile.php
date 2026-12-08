<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Document\SlipPlace;
use App\Enum\Mission\MissionModule;
use App\Service\Document\Generator\InvoiceOrder;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/mission.yaml` read and checked for its shape (review 2.12b): the mission of lot 2
 * the demonstration's distributions play in development, and the pièces of April it is played on
 * - each a generator's order (DemoDocumentFile::orderOf()) with the errors slipped into it.
 *
 * @phpstan-type SlipRow array{target: string, place: SlipPlace, wrong: string}
 * @phpstan-type TaskRow array{key: string, title: string, instruction: string, check: string}
 */
final readonly class DemoMissionFile
{
    /**
     * @param list<array{order: InvoiceOrder, errors: list<SlipRow>}> $pieces
     * @param list<MissionModule>                                       $modules
     * @param list<string>                                              $activities
     * @param list<TaskRow>                                             $tasks
     */
    private function __construct(
        public array $pieces,
        public string $title,
        public string $statement,
        public \DateTimeImmutable $date,
        public int $dueDays,
        public AssistanceLevel $level,
        public AccountingBehaviour $behaviour,
        public array $modules,
        public array $activities,
        public array $tasks,
    ) {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        $list = \is_array($data) ? ($data['pieces'] ?? null) : null;
        $mission = \is_array($data) ? ($data['mission'] ?? null) : null;
        if (!\is_array($list) || !array_is_list($list) || !\is_array($mission)) {
            throw new \InvalidArgumentException($origin.' : une liste « pieces » et un dictionnaire « mission » sont attendus.');
        }
        $pieces = [];
        foreach ($list as $index => $piece) {
            $where = 'mission.yaml : pieces['.$index.']';
            $errors = [];
            $rows = \is_array($piece) ? ($piece['errors'] ?? []) : [];
            foreach (\is_array($rows) ? $rows : [] as $i => $row) {
                $place = \is_array($row) ? SlipPlace::tryFrom(self::text($row['place'] ?? null)) : null;
                if (!\is_array($row) || null === $place || '' === self::text($row['target'] ?? null) || '' === self::text($row['wrong'] ?? null)) {
                    throw new \InvalidArgumentException($where.'.errors['.$i.'] : une cible, une place (reading, proposal, both) et une valeur fausse sont attendues.');
                }
                $errors[] = ['target' => self::text($row['target']), 'place' => $place, 'wrong' => self::text($row['wrong'])];
            }
            $pieces[] = ['order' => DemoDocumentFile::orderOf($piece, $where), 'errors' => $errors];
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', self::text($mission['date'] ?? null));
        $level = AssistanceLevel::tryFrom(self::text($mission['level'] ?? null));
        $behaviour = AccountingBehaviour::tryFrom(self::text($mission['behaviour'] ?? null));
        $dueDays = $mission['due_days'] ?? null;
        if (false === $date || null === $level || null === $behaviour || !\is_int($dueDays) || $dueDays < 1) {
            throw new \InvalidArgumentException('mission.yaml : mission : une date (aaaa-mm-jj), un niveau, un comportement et un délai de rendu en jours sont attendus.');
        }
        $modules = [];
        foreach (self::texts($mission['modules'] ?? null) as $module) {
            $modules[] = MissionModule::tryFrom($module) ?? throw new \InvalidArgumentException('mission.yaml : module inconnu : '.$module);
        }
        $tasks = [];
        $rows = $mission['tasks'] ?? null;
        foreach (\is_array($rows) ? $rows : [] as $i => $row) {
            if (!\is_array($row)) {
                throw new \InvalidArgumentException('mission.yaml : mission.tasks['.$i.'] : un dictionnaire est attendu.');
            }
            $tasks[] = ['key' => self::text($row['key'] ?? null), 'title' => self::text($row['title'] ?? null), 'instruction' => self::text($row['instruction'] ?? null), 'check' => self::text($row['check'] ?? null)];
        }

        return new self($pieces, self::text($mission['title'] ?? null), self::text($mission['statement'] ?? null), $date, $dueDays, $level, $behaviour, $modules, self::texts($mission['activities'] ?? null), $tasks);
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
