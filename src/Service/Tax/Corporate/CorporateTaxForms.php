<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * The 2058-A, 2058-B (frame I) and 2058-C of a millésime, read whole from the regulatory values
 * (fiscal.corporate_tax.form_2058a, form_2058b, form_2058c). No case is written in the code: it knows
 * roles (« the taxable profit », « the deficits imputed »), the cases and labels come from the
 * millésime, and so do the accounts a line is read on. Pure once built.
 */
final readonly class CorporateTaxForms
{
    public const array RESULT_ROLES = ['profit', 'loss', 'imputed', 'taxable', 'to_carry'];
    public const array LOSS_ROLES = ['carried_forward', 'imputed', 'remaining', 'year_loss', 'total'];

    /**
     * @param list<TaxFormLine>         $reintegrations
     * @param list<TaxFormLine>         $deductions
     * @param array<string, TaxFormBox> $result         role => case (RESULT_ROLES)
     * @param array<string, TaxFormBox> $losses         role => case (LOSS_ROLES)
     * @param list<TaxFormLine>         $origins
     * @param list<TaxFormLine>         $allocations
     */
    public function __construct(
        public array $reintegrations,
        public TaxFormBox $reintegrationsTotal,
        public array $deductions,
        public TaxFormBox $deductionsTotal,
        public array $result,
        public array $losses,
        public array $origins,
        public TaxFormBox $originsTotal,
        public array $allocations,
        public TaxFormBox $allocationsTotal,
    ) {
    }

    public static function of(RegulatorySnapshot $regulatory): self
    {
        $a = self::tree($regulatory, 'fiscal.corporate_tax.form_2058a');
        $b = self::tree($regulatory, 'fiscal.corporate_tax.form_2058b');
        $c = self::tree($regulatory, 'fiscal.corporate_tax.form_2058c');
        $result = [];
        foreach (self::RESULT_ROLES as $role) {
            $result[$role] = self::box(self::node(self::node($a, 'result'), $role));
        }
        $losses = [];
        foreach (self::LOSS_ROLES as $role) {
            $losses[$role] = self::box(self::node($b, $role));
        }

        return new self(
            self::lines($a, 'reintegrations'),
            self::box(self::node($a, 'reintegrations_total')),
            self::lines($a, 'deductions'),
            self::box(self::node($a, 'deductions_total')),
            $result,
            $losses,
            self::lines($c, 'origins'),
            self::box(self::node($c, 'origins_total')),
            self::lines($c, 'allocations'),
            self::box(self::node($c, 'allocations_total')),
        );
    }

    /** @return list<TaxFormLine> the lines of the 2058-A, reintegrations then deductions */
    public function resultLines(): array
    {
        return [...$this->reintegrations, ...$this->deductions];
    }

    /** @return list<TaxFormLine> the lines of the 2058-C, origins then allocations */
    public function allocationLines(): array
    {
        return [...$this->origins, ...$this->allocations];
    }

    public function line(string $code): ?TaxFormLine
    {
        foreach ([...$this->resultLines(), ...$this->allocationLines()] as $line) {
            if ($line->code === $code) {
                return $line;
            }
        }

        return null;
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
     * @return array<string, mixed>
     */
    private static function node(array $tree, string $key): array
    {
        $node = $tree[$key] ?? null;
        if (!\is_array($node)) {
            throw new MissingRegulatoryValue(\sprintf('A 2058 form has no « %s ».', $key));
        }

        return self::stringKeys($node);
    }

    /**
     * @param array<array-key, mixed> $tree
     *
     * @return list<TaxFormLine>
     */
    private static function lines(array $tree, string $key): array
    {
        $lines = [];
        $all = $tree[$key] ?? null;
        foreach (\is_array($all) ? $all : [] as $node) {
            if (!\is_array($node)) {
                throw new MissingRegulatoryValue(\sprintf('A line of « %s » is not a structure.', $key));
            }
            $books = $node['books'] ?? null;
            if (null !== $books && !\in_array($books, ['profit', 'loss', 'debit_balance', 'debit_movements', 'credit_movements'], true)) {
                throw new MissingRegulatoryValue(\sprintf('A 2058 line reads its books in an unknown way (« %s »).', \is_string($books) ? $books : '?'));
            }
            $lines[] = new TaxFormLine(self::text($node, 'code'), self::text($node, 'label'), $books, self::texts($node, 'accounts'), self::texts($node, 'sum'));
        }
        if ([] === $lines) {
            throw new MissingRegulatoryValue(\sprintf('A 2058 form has no « %s ».', $key));
        }

        return $lines;
    }

    /** @param array<array-key, mixed> $node */
    private static function box(array $node): TaxFormBox
    {
        return new TaxFormBox(self::text($node, 'code'), self::text($node, 'label'));
    }

    /** @param array<array-key, mixed> $node */
    private static function text(array $node, string $key): string
    {
        $value = $node[$key] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new MissingRegulatoryValue(\sprintf('A 2058 form line has no « %s ».', $key));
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

        return array_values(array_map(static fn (mixed $value): string => \is_string($value) ? $value : throw new MissingRegulatoryValue(\sprintf('« %s » holds a value that is not a text.', $key)), \is_array($values) ? $values : []));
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
