<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Enum\Analytics\AnalyticMovementKind;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/analytics.yaml` read and checked for its shape (lot 5, step 5.1): the axes and their
 * sections, the keys, each account's ventilation by default or « non incorporable », the analytic
 * operations, the cost studies (step 5.2). What they say is AnalyticStructure's, AnalyticMovements'
 * and CostStudies' to check: a refusal fails the installation.
 *
 * @phpstan-type DemoCostStudy array{label: string, axis: string, start: string, end: string, directAccounts: string, labourRate: string, centres: list<array<string, string>>, products: list<array<string, string>>}
 */
final readonly class DemoAnalyticsFile
{
    /**
     * @param list<array{code: string, label: string, sections: list<array{code: string, label: string}>}>                               $axes
     * @param list<array{code: string, label: string, spec: string}>                                                                     $keys
     * @param list<array{account: string, spec: string, nonIncorporable: bool}>                                                          $accounts
     * @param list<array{kind: AnalyticMovementKind, date: string, label: string, account: string, lines: list<array<string, string>>}> $movements
     * @param list<DemoCostStudy>                                                                                                       $costStudies
     */
    private function __construct(
        public array $axes,
        public array $keys,
        public array $accounts,
        public array $movements,
        public array $costStudies = [],
    ) {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException($origin.' : un dictionnaire est attendu.');
        }
        $axes = [];
        foreach (self::list($data, 'axes') as $index => $axis) {
            $sections = [];
            foreach (self::list($axis, 'sections', 'axes['.$index.']') as $i => $section) {
                $sections[] = ['code' => self::text($section, 'code', 'axes['.$index.'].sections['.$i.']'), 'label' => self::text($section, 'label', 'axes['.$index.'].sections['.$i.']')];
            }
            $axes[] = ['code' => self::text($axis, 'code', 'axes['.$index.']'), 'label' => self::text($axis, 'label', 'axes['.$index.']'), 'sections' => $sections];
        }
        $keys = [];
        foreach (self::list($data, 'keys') as $index => $key) {
            $keys[] = ['code' => self::text($key, 'code', 'keys['.$index.']'), 'label' => self::text($key, 'label', 'keys['.$index.']'), 'spec' => self::text($key, 'spec', 'keys['.$index.']')];
        }
        $accounts = [];
        foreach (self::list($data, 'accounts') as $index => $account) {
            $where = 'accounts['.$index.']';
            $number = self::text($account, 'account', $where);
            if (1 !== preg_match('/^\d{6,8}$/', $number)) {
                throw new \InvalidArgumentException($where.'.account : un numéro de compte entre guillemets est attendu.');
            }
            $accounts[] = ['account' => $number, 'spec' => \is_string($account['spec'] ?? null) ? $account['spec'] : '', 'nonIncorporable' => true === ($account['non_incorporable'] ?? false)];
        }
        $movements = [];
        foreach (self::list($data, 'movements') as $index => $movement) {
            $where = 'movements['.$index.']';
            $kind = AnalyticMovementKind::tryFrom(self::text($movement, 'kind', $where)) ?? throw new \InvalidArgumentException($where.'.kind : reallocation, supplementary ou incorporation_difference est attendu.');
            $lines = [];
            foreach (self::list($movement, 'lines', $where) as $i => $line) {
                $lines[] = ['section' => self::text($line, 'section', $where.'.lines['.$i.']'), 'amount' => str_replace('.', ',', self::text($line, 'amount', $where.'.lines['.$i.']'))];
            }
            $movements[] = ['kind' => $kind, 'date' => self::text($movement, 'date', $where), 'label' => self::text($movement, 'label', $where), 'account' => \is_string($movement['account'] ?? null) ? $movement['account'] : '', 'lines' => $lines];
        }

        $studies = [];
        foreach (\array_key_exists('cost_studies', $data) ? self::list($data, 'cost_studies') : [] as $index => $study) {
            $studies[] = self::costStudyOf($study, 'cost_studies['.$index.']');
        }

        return new self($axes, $keys, $accounts, $movements, $studies);
    }

    /**
     * A cost study's hypotheses as the file writes them (also a mission's answer, review 5.8).
     *
     * @param array<mixed> $study
     *
     * @return DemoCostStudy
     */
    public static function costStudyOf(array $study, string $where): array
    {
        $rows = static function (string $key) use ($study, $where): array {
            $rows = [];
            foreach (self::list($study, $key, $where) as $row) {
                $rows[] = array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $row);
            }

            return $rows;
        };

        return [
            'label' => self::text($study, 'label', $where),
            'axis' => self::text($study, 'axis', $where),
            'start' => self::text($study, 'start', $where),
            'end' => self::text($study, 'end', $where),
            'directAccounts' => \is_string($study['direct_accounts'] ?? null) ? $study['direct_accounts'] : '',
            'labourRate' => self::text($study, 'labour_rate', $where),
            'centres' => $rows('centres'),
            'products' => $rows('products'),
        ];
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<mixed>>
     */
    private static function list(array $data, string $key, string $where = ''): array
    {
        $list = $data[$key] ?? null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException(ltrim($where.'.'.$key, '.').' : une liste est attendue.');
        }
        foreach ($list as $index => $item) {
            if (!\is_array($item)) {
                throw new \InvalidArgumentException(ltrim($where.'.'.$key, '.').'['.$index.'] : un dictionnaire est attendu.');
            }
        }

        /* @var list<array<mixed>> $list */
        return $list;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $key, string $where): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException($where.'.'.$key.' : un texte est attendu.');
        }

        return $value;
    }
}
