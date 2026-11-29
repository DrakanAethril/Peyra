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
 */
final readonly class LiasseForms
{
    public const array FORMS = ['2050', '2051', '2052', '2053'];
    public const array RESULT_2065 = ['normal', 'reduced', 'loss'];

    /**
     * @param list<LiasseForm>                         $forms
     * @param list<array{code: string, title: string}> $frames2065
     * @param array<string, string>                    $result2065 role (RESULT_2065) => label
     * @param list<LiasseControlRule>                  $controls
     */
    public function __construct(
        public array $forms,
        public string $title2065,
        public array $frames2065,
        public array $result2065,
        public array $controls,
    ) {
    }

    public static function of(RegulatorySnapshot $regulatory): self
    {
        $forms = [];
        foreach (self::FORMS as $key) {
            $forms[] = self::parseForm($key, self::tree($regulatory, 'fiscal.corporate_tax.form_'.$key));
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
            $controls[] = new LiasseControlRule(self::text($node, 'key'), self::text($node, 'label'), self::texts($node, 'left'), self::texts($node, 'right'), true === ($node['portal'] ?? false));
        }
        if ([] === $controls) {
            throw new MissingRegulatoryValue('The tax return has no coherence control.');
        }

        return new self($forms, self::text($tree, 'title'), $frames, $result, $controls);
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
