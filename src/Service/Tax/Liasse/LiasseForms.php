<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * The tax return of the régime réel normal as a millésime writes it (step 3.7b): the 2050, 2051, 2052
 * and 2053 (fiscal.corporate_tax.form_2050 … form_2053: sections, lines, cases, totals, roles), the
 * frames of the 2065 and its frame C (form_2065), and the coherence controls between the tables
 * (liasse_controls). No case is written in the code: it names roles (`role('net_result')`). Pure once
 * built.
 *
 * The annexed tables (step 3.7c): the 2054 to 2057 the same way, and the 2059-A (form_2059a), which
 * prints no case: one line per fixed asset disposed of in the exercise (`$disposals`), its cases named
 * `2059A-<asset>-<column>`, the totals `2059A-<column>`. The 2059-B, C and D are listed as « néant ».
 */
final readonly class LiasseForms
{
    public const array FORMS = ['2050', '2051', '2052', '2053', '2054', '2055', '2056', '2057'];
    public const string DISPOSALS = '2059a';
    public const string PREFIX_2059A = '2059A-';
    /** The columns of the 2059-A Peyra feeds, by their key in form_2059a. */
    public const array DISPOSAL_COLUMNS = ['origin', 'tax_free', 'other', 'price', 'short'];
    public const array RESULT_2065 = ['normal', 'reduced', 'loss'];

    /**
     * @param list<LiasseForm>                         $forms
     * @param list<array{code: string, title: string}> $frames2065
     * @param array<string, string>                    $result2065 role (RESULT_2065) => label
     * @param list<LiasseControlRule>                  $controls
     * @param list<string>                             $empty2059 the 2059-B, C and D the dossier never feeds
     */
    public function __construct(
        public array $forms,
        public string $title2065,
        public array $frames2065,
        public array $result2065,
        public array $controls,
        public array $empty2059 = [],
    ) {
    }

    /**
     * @param list<array{key: string, label: string}> $disposals the 2059-A's lines: the fixed assets disposed of in the exercise
     */
    public static function of(RegulatorySnapshot $regulatory, array $disposals = []): self
    {
        $forms = [];
        foreach (self::FORMS as $key) {
            $forms[] = self::parseForm($key, self::tree($regulatory, 'fiscal.corporate_tax.form_'.$key));
        }
        $tree2059 = self::tree($regulatory, 'fiscal.corporate_tax.form_'.self::DISPOSALS);
        $forms[] = self::disposalForm($tree2059, $disposals);
        $seen = [];
        foreach ($forms as $form) {
            foreach ($form->lines() as $line) {
                foreach ($line->presentCodes() as $code) {
                    $seen[$code] = isset($seen[$code]) ? throw new MissingRegulatoryValue(\sprintf('The case %s is printed twice on the tax return.', $code)) : true;
                }
            }
        }
        $tree = self::tree($regulatory, 'fiscal.corporate_tax.form_2065');
        $frames = [];
        foreach (self::listOf($tree, 'frames') as $frame) {
            $frames[] = ['code' => self::text($frame, 'code'), 'title' => self::text($frame, 'title')];
        }
        $result = [];
        $labels = self::mapOf($tree, 'result');
        foreach (self::RESULT_2065 as $role) {
            $result[$role] = self::text($labels, $role);
        }
        $controls = [];
        $all = $regulatory->value('fiscal.corporate_tax.liasse_controls')->getTree();
        foreach (\is_array($all) ? $all : [] as $node) {
            if (!\is_array($node)) {
                throw new MissingRegulatoryValue('A control of the tax return is not a structure.');
            }
            $tolerance = $node['tolerance'] ?? 0;
            $controls[] = new LiasseControlRule(self::text($node, 'key'), self::text($node, 'label'), self::texts($node, 'left'), self::texts($node, 'right'), true === ($node['portal'] ?? false), self::wholeEuros($tolerance));
        }
        if ([] === $controls) {
            throw new MissingRegulatoryValue('The tax return has no coherence control.');
        }

        return new self($forms, self::text($tree, 'title'), $frames, $result, $controls, self::texts($tree2059, 'empty'));
    }

    /** The case of a 2059-A column: an element's (`$asset`), or the column's total. */
    public static function disposalCode(string $column, ?string $asset = null): string
    {
        return self::PREFIX_2059A.(null === $asset ? '' : $asset.'-').$column;
    }

    /**
     * The disposed assets a set of cases names (a filed return's), so that the 2059-A drawn for it has its lines.
     *
     * @param array<string, int> $values
     *
     * @return list<array{key: string, label: string}>
     */
    public static function disposalsIn(array $values): array
    {
        $keys = [];
        foreach (array_keys($values) as $code) {
            if (1 === preg_match('/^'.preg_quote(self::PREFIX_2059A, '/').'([A-Za-z0-9_]+)-[a-z_]+$/', $code, $match)) {
                $keys[$match[1]] = true;
            }
        }

        return array_map(static fn (string $key): array => ['key' => $key, 'label' => 'Élément '.$key], array_map('strval', array_keys($keys)));
    }

    public function form(string $key): ?LiasseForm
    {
        foreach ($this->forms as $form) {
            if ($form->key === $key) {
                return $form;
            }
        }

        return null;
    }

    /** The case a role names (`assets_gross`, `net_result`…), on whichever form carries it. */
    public function role(string $role): string
    {
        foreach ($this->forms as $form) {
            if (isset($form->roles[$role])) {
                return $form->roles[$role];
            }
        }

        throw new \LogicException(\sprintf('No case has the role « %s ».', $role));
    }

    /** @return list<LiasseLine> every line of the 2050 to 2053, in order */
    public function lines(): array
    {
        return array_merge(...array_map(static fn (LiasseForm $form): array => $form->lines(), $this->forms));
    }

    /** @return array<string, list<string>> every total of the forms: case => the cases it adds */
    public function sums(): array
    {
        $sums = [];
        foreach ($this->lines() as $line) {
            $sums += $line->sums;
        }

        return $sums;
    }

    /** @return list<string> the cases fed from the books or typed: every case no total computes */
    public function enteredCodes(): array
    {
        return array_merge(...array_map(static fn (LiasseLine $line): array => $line->enteredCodes(), $this->lines()));
    }

    /** The label of a case's line, for the messages. */
    public function labelOf(string $code): ?string
    {
        foreach ($this->lines() as $line) {
            if (\in_array($code, $line->codes, true)) {
                return $line->label;
            }
        }

        return null;
    }

    /**
     * The 2059-A as a form: its columns (form_2059a, a column's `sum` naming other columns), a line per
     * disposed asset, then the totals of every column.
     *
     * @param array<string, mixed>                    $tree
     * @param list<array{key: string, label: string}> $disposals
     */
    private static function disposalForm(array $tree, array $disposals): LiasseForm
    {
        $columns = [];
        foreach (self::listOf($tree, 'columns') as $node) {
            $sum = [];
            foreach (self::texts($node, 'sum') as $term) {
                $sum[] = $term;
            }
            $columns[self::text($node, 'key')] = ['label' => self::text($node, 'label'), 'sum' => $sum];
        }
        foreach (self::DISPOSAL_COLUMNS as $key) {
            if (!isset($columns[$key])) {
                throw new MissingRegulatoryValue(\sprintf('The 2059-A has no column « %s ».', $key));
            }
        }
        $term = static fn (string $term, ?string $asset): string => str_starts_with($term, '-') ? '-'.self::disposalCode(substr($term, 1), $asset) : self::disposalCode($term, $asset);
        $lines = [];
        foreach ($disposals as $disposal) {
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/', $disposal['key'])) {
                throw new \LogicException(\sprintf('« %s » cannot name a line of the 2059-A.', $disposal['key']));
            }
            $sums = [];
            foreach ($columns as $key => $column) {
                if ([] !== $column['sum']) {
                    $sums[self::disposalCode($key, $disposal['key'])] = array_map(static fn (string $one): string => $term($one, $disposal['key']), $column['sum']);
                }
            }
            $lines[] = new LiasseLine(array_map(static fn (string $key): string => self::disposalCode($key, $disposal['key']), array_keys($columns)), $disposal['label'], null, $sums);
        }
        $totals = [];
        foreach (array_keys($columns) as $key) {
            $totals[self::disposalCode($key)] = array_map(static fn (array $disposal): string => self::disposalCode($key, $disposal['key']), $disposals);
        }
        $lines[] = new LiasseLine(array_map(static fn (string $key): string => self::disposalCode($key), array_keys($columns)), self::text($tree, 'total'), null, $totals);

        return new LiasseForm(self::DISPOSALS, self::text($tree, 'form'), self::text($tree, 'title'), [new LiasseSection(null, array_column($columns, 'label'), false, $lines)], []);
    }

    /** @param array<string, mixed> $tree */
    private static function parseForm(string $key, array $tree): LiasseForm
    {
        $sections = [];
        foreach (self::listOf($tree, 'sections') as $node) {
            $columns = self::texts($node, 'columns');
            $lines = [];
            foreach (self::listOf($node, 'lines') as $line) {
                $codes = [];
                foreach (\is_array($line['codes'] ?? null) ? $line['codes'] : [] as $code) {
                    $codes[] = \is_string($code) && '' !== $code ? $code : (null === $code ? null : throw new MissingRegulatoryValue(\sprintf('Form %s: a case is not a text.', $key)));
                }
                if (\count($codes) !== \count($columns) || [] === array_filter($codes)) {
                    throw new MissingRegulatoryValue(\sprintf('Form %s: « %s » has %d cases for %d columns.', $key, \is_string($line['label'] ?? null) ? $line['label'] : '?', \count($codes), \count($columns)));
                }
                $sums = [];
                foreach (\is_array($line['sums'] ?? null) ? $line['sums'] : [] as $code => $terms) {
                    $sums[(string) $code] = self::texts(['terms' => $terms], 'terms');
                }
                $heading = $line['heading'] ?? null;
                $lines[] = new LiasseLine($codes, self::text($line, 'label'), \is_string($heading) ? $heading : null, $sums);
            }
            $title = $node['title'] ?? null;
            $sections[] = new LiasseSection(\is_string($title) ? $title : null, $columns, 'true' === ($node['net'] ?? null) || true === ($node['net'] ?? null), $lines);
        }
        $roles = [];
        foreach (self::mapOf($tree, 'roles', true) as $role => $code) {
            $roles[(string) $role] = \is_string($code) ? $code : throw new MissingRegulatoryValue(\sprintf('Form %s: the role « %s » names no case.', $key, $role));
        }

        return new LiasseForm($key, self::text($tree, 'form'), self::text($tree, 'title'), $sections, $roles);
    }

    /** @return array<string, mixed> */
    private static function tree(RegulatorySnapshot $regulatory, string $key): array
    {
        $tree = $regulatory->value($key)->getTree();
        if (!\is_array($tree)) {
            throw new MissingRegulatoryValue(\sprintf('%s is not a structure.', $key));
        }

        return self::stringKeys($tree);
    }

    /**
     * @param array<array-key, mixed> $tree
     *
     * @return list<array<string, mixed>>
     */
    private static function listOf(array $tree, string $key): array
    {
        $all = $tree[$key] ?? null;
        if (!\is_array($all) || [] === $all) {
            throw new MissingRegulatoryValue(\sprintf('A form of the tax return has no « %s ».', $key));
        }
        $nodes = [];
        foreach ($all as $node) {
            $nodes[] = \is_array($node) ? self::stringKeys($node) : throw new MissingRegulatoryValue(\sprintf('An entry of « %s » is not a structure.', $key));
        }

        return $nodes;
    }

    /**
     * @param array<array-key, mixed> $tree
     *
     * @return array<string, mixed>
     */
    private static function mapOf(array $tree, string $key, bool $optional = false): array
    {
        $node = $tree[$key] ?? null;
        if (!\is_array($node)) {
            return $optional ? [] : throw new MissingRegulatoryValue(\sprintf('A form of the tax return has no « %s ».', $key));
        }

        return self::stringKeys($node);
    }

    /** A tolerance in whole euros, as the stored tree gives it back (a number or its text). */
    private static function wholeEuros(mixed $value): int
    {
        $text = \is_int($value) || \is_string($value) ? (string) $value : (\is_float($value) && floor($value) === $value ? (string) (int) $value : '');

        return 1 === preg_match('/^\d{1,6}$/', $text) ? (int) $text : throw new MissingRegulatoryValue('A control\'s tolerance is whole euros.');
    }

    /** @param array<array-key, mixed> $node */
    private static function text(array $node, string $key): string
    {
        $value = $node[$key] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new MissingRegulatoryValue(\sprintf('A form of the tax return has no « %s ».', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return list<string>
     */
    private static function texts(array $node, string $key): array
    {
        $values = $node[$key] ?? [];

        return array_values(array_map(static fn (mixed $value): string => \is_string($value) && '' !== $value ? $value : throw new MissingRegulatoryValue(\sprintf('« %s » holds a value that is not a text.', $key)), \is_array($values) ? $values : []));
    }

    /**
     * @param array<array-key, mixed> $tree
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $tree): array
    {
        $out = [];
        foreach ($tree as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
