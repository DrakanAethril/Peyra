<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The correspondences of the financial statements' posts with the tax return's cases that Peyra ships
 * (`fixtures/accounting/liasse/`, step 3.7b), one per chart that has statements: the PCG 2025 and 2026.
 * The earlier PCG has none (plan README § 9 bis). Each file is checked whole when first read, then kept
 * for the life of the worker.
 */
final class LiasseMappings
{
    /** @var array<string, LiasseMapping|null> by chart code */
    private array $read = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/fixtures/accounting/liasse')]
        private readonly string $directory,
    ) {
    }

    public function for(?string $chart): ?LiasseMapping
    {
        if (null === $chart || 1 !== preg_match('/^[a-z0-9-]+$/', $chart)) {
            return null;
        }
        if (!\array_key_exists($chart, $this->read)) {
            $file = $this->directory.'/'.$chart.'.yaml';
            $this->read[$chart] = is_file($file) ? self::parse($file) : null;
        }

        return $this->read[$chart];
    }

    /** @return list<string> the charts that have a correspondence */
    public function charts(): array
    {
        $charts = array_map(static fn (string $file): string => basename($file, '.yaml'), glob($this->directory.'/*.yaml') ?: []);
        sort($charts);

        return $charts;
    }

    public static function parse(string $file): LiasseMapping
    {
        $fault = static fn (string $what): \LogicException => new \LogicException(basename($file).': '.$what);
        $data = Yaml::parseFile($file);
        if (!\is_array($data)) {
            throw $fault('not a map');
        }
        $rounding = [];
        $roles = \is_array($data['rounding'] ?? null) ? $data['rounding'] : [];
        foreach (LiasseMapping::ROUNDING as $role) {
            $rounding[$role] = \is_string($roles[$role] ?? null) ? $roles[$role] : throw $fault('rounding: « '.$role.' » names no case');
        }
        $sources = [];
        $seen = [];
        foreach (\is_array($data['cases'] ?? null) ? $data['cases'] : throw $fault('cases: a list is expected') as $i => $entry) {
            if (!\is_array($entry) || !\is_string($entry['case'] ?? null) || '' === $entry['case']) {
                throw $fault('cases['.$i.']: a case is expected');
            }
            $case = $entry['case'];
            if (isset($seen[$case])) {
                throw $fault('cases: '.$case.' twice');
            }
            $seen[$case] = true;
            $posts = self::texts($entry['posts'] ?? null, $case.': posts', $fault);
            if ([] === $posts) {
                throw $fault($case.': no post');
            }
            $accounts = self::texts($entry['accounts'] ?? [], $case.': accounts', $fault);
            foreach ($accounts as $number) {
                if (1 !== preg_match('/^[1-8]\d{0,7}$/', $number)) {
                    throw $fault($case.': « '.$number.' » is not an account number');
                }
            }
            $note = $entry['note'] ?? null;
            $sources[] = new LiasseSource($case, $posts, true === ($entry['depreciation'] ?? false), $accounts, false !== ($entry['verified'] ?? true), \is_string($note) ? $note : null);
        }
        $chart = $data['chart'] ?? null;
        $forms = $data['forms'] ?? null;
        $note = $data['note'] ?? null;

        return new LiasseMapping(
            \is_string($chart) ? $chart : throw $fault('chart: a text is expected'),
            \is_string($forms) ? $forms : throw $fault('forms: a text is expected'),
            false !== ($data['verified'] ?? true),
            \is_string($note) ? $note : null,
            $rounding,
            $sources,
            \is_array($data['annex'] ?? null) ? self::annex($data['annex'], $fault) : throw $fault('annex: a map is expected'),
        );
    }

    /**
     * The annexed tables' correspondence (step 3.7c), read whole.
     *
     * @param array<array-key, mixed>           $data
     * @param \Closure(string): \LogicException $fault
     */
    private static function annex(array $data, \Closure $fault): LiasseAnnexMapping
    {
        $case = static fn (mixed $value, string $where): string => \is_string($value) && '' !== $value ? $value : throw $fault('annex: '.$where.': a case is expected');
        $optional = static fn (mixed $value, string $where): ?string => null === $value ? null : $case($value, $where);
        $accounts = static function (mixed $value, string $where) use ($fault): array {
            $numbers = self::texts($value, 'annex: '.$where.': accounts', $fault);
            foreach ($numbers as $number) {
                if (1 !== preg_match('/^[1-8]\d{0,7}$/', $number)) {
                    throw $fault('annex: '.$where.': « '.$number.' » is not an account number');
                }
            }

            return [] === $numbers ? throw $fault('annex: '.$where.': no account') : $numbers;
        };
        $rows = static fn (mixed $value, string $where): array => \is_array($value) && array_is_list($value) ? $value : throw $fault('annex: '.$where.': a list is expected');
        $map = static fn (mixed $value, string $where): array => \is_array($value) ? $value : throw $fault('annex: '.$where.': a map is expected');

        $register = [];
        foreach ($rows($data['register'] ?? null, 'register') as $i => $row) {
            $row = $map($row, 'register['.$i.']');
            $gross = array_map(static fn (mixed $code): string => $case($code, 'register['.$i.'].gross'), $rows($row['gross'] ?? null, 'register['.$i.'].gross'));
            $depreciation = array_map(static fn (mixed $code): string => $case($code, 'register['.$i.'].depreciation'), $rows($row['depreciation'] ?? [], 'register['.$i.'].depreciation'));
            if (3 !== \count($gross) || !\in_array(\count($depreciation), [0, 3], true)) {
                throw $fault('annex: register['.$i.']: three cases (start, increase, decrease) are expected');
            }
            $register[] = ['accounts' => $accounts($row['accounts'] ?? null, 'register['.$i.']'), 'gross' => $gross, 'depreciation' => $depreciation];
        }

        $movements = [];
        $all = $map($data['movements'] ?? null, 'movements');
        foreach (LiasseAnnexMapping::MOVEMENT_TABLES as $table) {
            foreach ($rows($all[$table] ?? null, 'movements.'.$table) as $i => $row) {
                $row = $map($row, 'movements.'.$table.'['.$i.']');
                $where = 'movements.'.$table.'['.$i.']';
                $movements[$table][] = ['accounts' => $accounts($row['accounts'] ?? null, $where), 'opening' => $optional($row['opening'] ?? null, $where), 'credit' => $optional($row['credit'] ?? null, $where), 'debit' => $optional($row['debit'] ?? null, $where)];
            }
        }

        $income = [];
        foreach ($rows($data['income'] ?? null, 'income') as $i => $row) {
            $row = $map($row, 'income['.$i.']');
            $income[] = ['case' => $case($row['case'] ?? null, 'income['.$i.']'), 'accounts' => $accounts($row['accounts'] ?? null, 'income['.$i.']')];
        }

        $maturities = [];
        $sides = $map($data['maturities'] ?? null, 'maturities');
        foreach (LiasseAnnexMapping::SIDES as $side) {
            $node = $map($sides[$side] ?? null, 'maturities.'.$side);
            $lines = [];
            foreach ($rows($node['lines'] ?? null, 'maturities.'.$side.'.lines') as $i => $line) {
                $line = $map($line, 'maturities.'.$side.'['.$i.']');
                $where = 'maturities.'.$side.'['.$i.']';
                $lines[] = ['case' => $case($line['case'] ?? null, $where), 'accounts' => $accounts($line['accounts'] ?? null, $where), 'short' => $optional($line['short'] ?? null, $where), 'long' => $optional($line['long'] ?? null, $where)];
            }
            $maturities[$side] = [
                'posts' => self::texts($node['posts'] ?? null, 'annex: maturities.'.$side.'.posts', $fault),
                'short' => $case($node['short'] ?? null, 'maturities.'.$side.'.short'),
                'long' => $optional($node['long'] ?? null, 'maturities.'.$side.'.long'),
                'lines' => $lines,
            ];
        }
        $note = $data['note'] ?? null;

        return new LiasseAnnexMapping(false !== ($data['verified'] ?? true), \is_string($note) ? $note : null, $register, $movements, $income, $maturities);
    }

    /**
     * @param \Closure(string): \LogicException $fault
     *
     * @return list<string>
     */
    private static function texts(mixed $value, string $where, \Closure $fault): array
    {
        if (!\is_array($value)) {
            throw $fault($where.': a list is expected');
        }
        $texts = [];
        foreach ($value as $text) {
            $texts[] = \is_string($text) && '' !== $text ? $text : throw $fault($where.': texts are expected');
        }

        return $texts;
    }
}
