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
        );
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
