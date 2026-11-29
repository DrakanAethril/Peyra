<?php

declare(strict_types=1);

namespace App\Enum\Closing;

/**
 * A cycle of the year-end inventory work (step 3.5; design-ux.md § 2.5 « Travaux d'inventaire », by
 * cycle): each one keeps its hypotheses (InventoryWork) and has its assistant, which proposes one entry
 * of the general journal under the pièce `INV-<code>-<exercice>`, dated the exercise's last day. The
 * reversals (« extournes ») of the previous exercise's accruals have no hypotheses: they are read from
 * the books and proposed on the exercise's first day under `EXT-<exercice>`.
 */
enum InventoryWorkKind: string
{
    case Reversals = 'reversals';
    case Stocks = 'stocks';
    case Receivables = 'receivables';
    case Securities = 'securities';
    case Accruals = 'accruals';
    case Provisions = 'provisions';
    case Conversion = 'conversion';
    case Loans = 'loans';

    public function label(): string
    {
        return match ($this) {
            self::Reversals => 'Extournes',
            self::Stocks => 'Stocks',
            self::Receivables => 'Créances clients',
            self::Securities => 'Titres',
            self::Accruals => 'Régularisations',
            self::Provisions => 'Provisions pour risques et charges',
            self::Conversion => 'Écarts de conversion',
            self::Loans => 'Emprunts',
        };
    }

    /** What the cycle's entry does, in one line of the dashboard. */
    public function description(): string
    {
        return match ($this) {
            self::Reversals => 'Contrepassation, au premier jour de l’exercice, des régularisations, des intérêts courus et des écarts de conversion de l’exercice précédent.',
            self::Stocks => 'Annulation du stock initial, constatation du stock final, dépréciation des stocks.',
            self::Receivables => 'Créances douteuses, dépréciation, créances irrécouvrables.',
            self::Securities => 'Dépréciation des titres de participation, des autres titres et des valeurs mobilières de placement.',
            self::Accruals => 'Charges et produits constatés d’avance, factures non parvenues et à établir, avoirs à recevoir et à établir, charges à payer.',
            self::Provisions => 'Constitution, complément ou reprise des provisions pour risques et charges.',
            self::Conversion => 'Créances et dettes en devises au cours de clôture, provision pour perte de change.',
            self::Loans => 'Tableau d’amortissement, intérêts courus, part du capital à moins d’un an pour l’annexe.',
        };
    }

    /** The pièce's middle part: `INV-REG-2026`, `EXT-2027`. */
    public function code(): string
    {
        return match ($this) {
            self::Reversals => 'EXT',
            self::Stocks => 'STK',
            self::Receivables => 'CLI',
            self::Securities => 'TIT',
            self::Accruals => 'REG',
            self::Provisions => 'PRV',
            self::Conversion => 'ECV',
            self::Loans => 'EMP',
        };
    }

    public function document(string $exercise): string
    {
        return self::Reversals === $this ? 'EXT-'.$exercise : 'INV-'.$this->code().'-'.$exercise;
    }

    /** Its entry is reversed on the next exercise's first day: the accruals, the accrued interest, the conversion differences. */
    public function isReversedAtOpening(): bool
    {
        return \in_array($this, [self::Accruals, self::Loans, self::Conversion], true);
    }

    /** Whether the cycle keeps hypotheses (all but the reversals, read from the books). */
    public function hasHypotheses(): bool
    {
        return self::Reversals !== $this;
    }
}
