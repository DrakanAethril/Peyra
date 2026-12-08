<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Dossier\TemplateLevel;
use App\Enum\Shared\BtsProcess;
use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/year.yaml` read whole (review 3.9 of lot 3): what makes the second template of the
 * demonstration, « Vasseur, exercice 2026 », out of the first quarter's - its date and its card in the
 * library, and the allocation of the result of 2025 the general meeting voted, written through the entry
 * template the file names (its typed lines by account, the third party of the dividends) - and the later terms of
 * employees this template alone carries (`terms`, step 9A.13: the minima of the collective agreement from 01/09/2026):
 * each row a registration number, a day, a base salary and, if it changes, the level.
 */
final readonly class DemoYearFile
{
    /**
     * @param array{title: string, description: string, level: TemplateLevel, processes: list<BtsProcess>}                              $library
     * @param array{date: \DateTimeImmutable, template: string, document: string, result: Money, lines: array<string, Money>, thirdParty: string} $allocation
     * @param list<array{number: string, from: \DateTimeImmutable, salary: Money, level: ?string}>                                                    $terms
     */
    private function __construct(public \DateTimeImmutable $dossierDate, public array $library, public array $allocation, public array $terms = [])
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data) || !\is_array($data['library'] ?? null) || !\is_array($data['allocation'] ?? null)) {
            throw new \InvalidArgumentException($origin.' : « dossier_date », « library » et « allocation » sont attendus.');
        }
        $day = static function (mixed $text, string $where) use ($origin): \DateTimeImmutable {
            $date = \is_string($text) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $text) : false;

            return false !== $date && $date->format('Y-m-d') === $text ? $date : throw new \InvalidArgumentException($origin.' : '.$where.' : une date AAAA-MM-JJ est attendue.');
        };
        $text = static fn (mixed $value, string $where): string => \is_string($value) && '' !== trim($value) ? trim($value) : throw new \InvalidArgumentException($origin.' : '.$where.' : un texte est attendu.');
        $allocation = $data['allocation'];
        $lines = [];
        foreach (\is_array($allocation['lines'] ?? null) ? $allocation['lines'] : [] as $account => $amount) {
            $lines[(string) $account] = Money::euros($text($amount, 'allocation.lines.'.$account));
        }
        $terms = [];
        foreach (\is_array($data['terms'] ?? null) ? $data['terms'] : [] as $index => $row) {
            $where = 'terms['.$index.']';
            if (!\is_array($row)) {
                throw new \InvalidArgumentException($origin.' : '.$where.' : {number, from, salary, level} est attendu.');
            }
            $salary = $text($row['salary'] ?? null, $where.'.salary');
            if (1 !== preg_match('/^\d+\.\d{2}$/', $salary)) {
                throw new \InvalidArgumentException($origin.' : '.$where.'.salary : un montant entre guillemets est attendu (« 1872.00 »).');
            }
            $terms[] = [
                'number' => $text($row['number'] ?? null, $where.'.number'),
                'from' => $day($row['from'] ?? null, $where.'.from'),
                'salary' => Money::euros($salary),
                'level' => isset($row['level']) ? $text($row['level'], $where.'.level') : null,
            ];
        }

        return new self(
            $day($data['dossier_date'] ?? null, 'dossier_date'),
            DemoCompanyFile::library($data['library']),
            [
                'date' => $day($allocation['date'] ?? null, 'allocation.date'),
                'template' => $text($allocation['template'] ?? null, 'allocation.template'),
                'document' => $text($allocation['document'] ?? null, 'allocation.document'),
                'result' => Money::euros($text($allocation['result'] ?? null, 'allocation.result')),
                'lines' => $lines,
                'thirdParty' => $text($allocation['third_party'] ?? null, 'allocation.third_party'),
            ],
            $terms,
        );
    }
}
