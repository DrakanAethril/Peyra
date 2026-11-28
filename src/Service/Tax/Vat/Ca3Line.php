<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * A line of the 3310-CA3 as `fiscal.vat.ca3_form_lines` describes it: its number, its wording, its box
 * and what it carries in Peyra (`cols`: base, base_tax, tax, total, of_which, rate, none).
 */
final readonly class Ca3Line
{
    public function __construct(public string $line, public string $label, public string $box, public string $cols)
    {
    }

    public function hasBase(): bool
    {
        return 'base' === $this->cols || 'base_tax' === $this->cols;
    }

    public function hasTax(): bool
    {
        return \in_array($this->cols, ['base_tax', 'tax', 'total', 'of_which'], true);
    }

    /** A line the person fills (typed at levels B, A and 0, computed at G); totals are the form's own. */
    public function isEntered(): bool
    {
        return \in_array($this->cols, ['base', 'base_tax', 'tax', 'of_which'], true);
    }

    public function isTotal(): bool
    {
        return 'total' === $this->cols;
    }

    /** Not built in Peyra: energy excise, the 3310-A annex, groups. */
    public function isOutOfScope(): bool
    {
        return 'none' === $this->cols;
    }
}
