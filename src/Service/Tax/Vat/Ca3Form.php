<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * The 3310-CA3 of a millésime, read whole from the regulatory values: its frames and lines
 * (`fiscal.vat.ca3_form_lines`), the chaining of its totals (`fiscal.vat.ca3_totals`) and the lines
 * each code of VAT feeds (`fiscal.vat.codes`). No line number is written in the code: what it knows
 * is roles (« the gross VAT », « the credit to carry »), the numbers come from the millésime.
 *
 * `complete()` is the form's own calculation - the totals and the balance from the detail lines -,
 * the same for a form computed from the books and for one a student types. Pure once built.
 */
final readonly class Ca3Form
{
    /**
     * @param list<array{title: string, lines: list<Ca3Line>}>                                                        $groups
     * @param array<string, string>                                                                                   $roles   role => line
     * @param array{gross: int, deductible: int}                                                                      $sums    role => group index
     * @param array<string, array{label: string, base: ?string, rates: array<string, string>, ofWhich: ?string, tax: ?string}> $codes
     */
    public function __construct(public array $groups, private array $roles, private array $sums, private array $codes)
    {
    }

    public static function of(RegulatorySnapshot $regulatory): self
    {
        $form = $regulatory->value('fiscal.vat.ca3_form_lines')->getTree();
        $groups = [];
        foreach (self::listOf($form, 'groups') as $group) {
            $lines = [];
            foreach (self::listOf($group, 'lines') as $line) {
                $lines[] = new Ca3Line(self::text($line, 'line'), self::text($line, 'label'), self::text($line, 'box'), self::text($line, 'cols'));
            }
            $groups[] = ['title' => self::text($group, 'title'), 'lines' => $lines];
        }
        $totals = $regulatory->value('fiscal.vat.ca3_totals')->getTree();
        $roles = [];
        $sums = ['gross' => 0, 'deductible' => 0];
        foreach (\is_array($totals) ? $totals : [] as $role => $node) {
            if (\is_array($node)) {
                $roles[(string) $role] = self::text($node, 'line');
                $sums['gross_vat' === $role ? 'gross' : 'deductible'] = (int) self::text($node, 'sums_group');
            } elseif (\is_string($node)) {
                $roles[(string) $role] = $node;
            }
        }
        $codes = [];
        $tree = $regulatory->value('fiscal.vat.codes')->getTree();
        foreach (\is_array($tree) ? $tree : [] as $code => $node) {
            if (!\is_array($node)) {
                continue;
            }
            $rates = [];
            foreach (\is_array($node['rate_lines'] ?? null) ? $node['rate_lines'] : [] as $rate => $line) {
                $rates[(string) $rate] = \is_string($line) ? $line : '';
            }
            $codes[(string) $code] = [
                'label' => self::text($node, 'label'),
                'base' => self::optional($node, 'base_line'),
                'rates' => $rates,
                'ofWhich' => self::optional($node, 'of_which_line'),
                'tax' => self::optional($node, 'tax_line'),
            ];
        }
        foreach (['gross_vat', 'deductible_vat', 'previous_credit', 'credit', 'vat_due', 'refund', 'credit_to_carry', 'net_vat_due', 'total_due'] as $role) {
            if (!isset($roles[$role])) {
                throw new MissingRegulatoryValue(\sprintf('fiscal.vat.ca3_totals has no « %s ».', $role));
            }
        }

        return new self($groups, $roles, $sums, $codes);
    }

    public function role(string $role): string
    {
        return $this->roles[$role] ?? throw new MissingRegulatoryValue(\sprintf('fiscal.vat.ca3_totals has no « %s ».', $role));
    }

    public function hasRole(string $role): bool
    {
        return isset($this->roles[$role]);
    }

    public function line(string $number): ?Ca3Line
    {
        foreach ($this->groups as $group) {
            foreach ($group['lines'] as $line) {
                if ($line->line === $number) {
                    return $line;
                }
            }
        }

        return null;
    }

    /**
     * The lines of a frame a screen draws: never what Peyra does not build; the totals and the refund
     * asked always; a computed form's lines that carry an amount; a typed form's every line to fill.
     *
     * @param list<Ca3Line>           $lines
     * @param array<string, Ca3Value> $shown
     *
     * @return list<Ca3Line>
     */
    public function displayed(array $lines, bool $computed, array $shown): array
    {
        return array_values(array_filter($lines, fn (Ca3Line $line): bool => !$line->isOutOfScope() && (
            $line->isTotal()
            || $line->line === $this->role('refund')
            || ($computed ? !($shown[$line->line] ?? new Ca3Value())->isEmpty() : $line->isEntered())
        )));
    }

    public function codeLabel(VatOperation $operation): string
    {
        return $this->codes[$operation->value]['label'] ?? $operation->value;
    }

    /** The line an operation's base goes to (A1, B2…), null for a deduction. */
    public function baseLine(VatOperation $operation): ?string
    {
        return $this->codes[$operation->value]['base'] ?? null;
    }

    /** The line of an operation's tax at a rate (08, 9B, I1…), or of a deduction (19, 20). */
    public function taxLine(VatOperation $operation, ?string $rate): ?string
    {
        $code = $this->codes[$operation->value] ?? null;
        if (null === $code) {
            return null;
        }
        if (null !== $code['tax']) {
            return $code['tax'];
        }

        return null === $rate ? null : ($code['rates'][$rate] ?? null);
    }

    public function ofWhichLine(VatOperation $operation): ?string
    {
        return $this->codes[$operation->value]['ofWhich'] ?? null;
    }

    /**
     * The whole form from its detail lines: the gross VAT and the deductible VAT summed over their
     * frames, then the VAT due or the credit, the credit to carry after the refund asked, the net
     * due. Detail lines that are totals are recomputed, never read.
     *
     * @param array<string, Ca3Value> $detail line => amounts in euros
     *
     * @return array<string, Ca3Value>
     */
    public function complete(array $detail): array
    {
        $values = [];
        foreach ($this->groups as $group) {
            foreach ($group['lines'] as $line) {
                if ($line->isEntered() && isset($detail[$line->line])) {
                    $values[$line->line] = new Ca3Value($line->hasBase() ? $detail[$line->line]->base : null, $line->hasTax() ? $detail[$line->line]->tax : null);
                }
            }
        }
        $gross = $this->sumTaxes($this->sums['gross'], $values, ['base_tax', 'tax']);
        $deductible = $this->sumTaxes($this->sums['deductible'], $values, ['tax']);
        $due = max(0, $gross - $deductible);
        $credit = max(0, $deductible - $gross);
        $refund = $values[$this->role('refund')]->tax ?? 0;
        $values[$this->role('gross_vat')] = new Ca3Value(null, $gross);
        $values[$this->role('deductible_vat')] = new Ca3Value(null, $deductible);
        $values[$this->role('vat_due')] = new Ca3Value(null, $due);
        $values[$this->role('credit')] = new Ca3Value(null, $credit);
        $values[$this->role('credit_to_carry')] = new Ca3Value(null, $credit - $refund);
        $values[$this->role('net_vat_due')] = new Ca3Value(null, $due);
        $values[$this->role('total_due')] = new Ca3Value(null, $due);

        return $values;
    }

    /**
     * What the form refuses once complete: a refund larger than the credit, a negative amount.
     *
     * @param array<string, Ca3Value> $values
     *
     * @return array<string, string> line => fault
     */
    public function faults(array $values): array
    {
        $faults = [];
        $refund = $values[$this->role('refund')]->tax ?? 0;
        $credit = $values[$this->role('credit')]->tax ?? 0;
        if ($refund > $credit) {
            $faults[$this->role('refund')] = \sprintf('Le remboursement demandé dépasse le crédit de la ligne %s.', $this->role('credit'));
        }
        foreach ($values as $line => $value) {
            if (($value->base ?? 0) < 0 || ($value->tax ?? 0) < 0) {
                $faults[(string) $line] ??= 'Un montant de la déclaration ne peut pas être négatif.';
            }
        }

        return $faults;
    }

    /**
     * @param array<string, Ca3Value> $values
     * @param list<string>            $cols
     */
    private function sumTaxes(int $group, array $values, array $cols): int
    {
        $sum = 0;
        foreach ($this->groups[$group]['lines'] ?? [] as $line) {
            if (\in_array($line->cols, $cols, true)) {
                $sum += $values[$line->line]->tax ?? 0;
            }
        }

        return $sum;
    }

    /** @return list<array<array-key, mixed>> */
    private static function listOf(mixed $node, string $key): array
    {
        $list = \is_array($node) && \is_array($node[$key] ?? null) ? $node[$key] : throw new MissingRegulatoryValue(\sprintf('The CA3 structure has no « %s ».', $key));

        return array_values(array_filter($list, 'is_array'));
    }

    /** @param array<array-key, mixed> $node */
    private static function text(array $node, string $key): string
    {
        $value = $node[$key] ?? null;

        return \is_string($value) ? $value : throw new MissingRegulatoryValue(\sprintf('The CA3 structure has no text « %s ».', $key));
    }

    /** @param array<array-key, mixed> $node */
    private static function optional(array $node, string $key): ?string
    {
        $value = $node[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
