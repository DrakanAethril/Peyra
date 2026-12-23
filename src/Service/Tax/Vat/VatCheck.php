<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * One control of the cadrage (step 3.1b): what the books hold (cents), what the return declares (whole
 * euros), and the gap split into its three causes - entries the preparation did not keep (`unread`),
 * the rounding to the euro (`rounding`), a return typed otherwise than the books give (`typed`). The
 * rounding alone is explained; any other cause is an écart.
 *
 * `explanations()` gives the amounts of the gap; `hints()` says the same without any, for whoever must
 * not read the tool's calculation (Assistance::calculatesVatReturn(), step 11.2b).
 */
final readonly class VatCheck
{
    /** The most entries a sentence names. */
    private const int NAMED = 5;

    /**
     * @param list<string>                            $lines     the CA3 lines the declared amount is read on
     * @param list<string>                            $documents the entries behind `unread`
     * @param string                                  $where     the accounts to read again, as a sentence names them
     * @param list<array{label: string, amount: int}> $steps     how the books' figure is reached, when it is not one account's movement
     */
    public function __construct(
        public string $label,
        public array $lines,
        public int $accounting,
        public int $declared,
        public int $unread,
        public int $rounding,
        public int $typed,
        public array $documents,
        public string $where,
        public array $steps = [],
    ) {
    }

    /** Books less return, in cents. */
    public function gap(): int
    {
        return $this->accounting - 100 * $this->declared;
    }

    public function isOk(): bool
    {
        return 0 === $this->unread && 0 === $this->typed;
    }

    /** @return list<string> */
    public function explanations(): array
    {
        $why = [];
        if (0 !== $this->rounding) {
            $why[] = \sprintf('Arrondi à l’euro des lignes de la déclaration : %s €.', self::euros($this->rounding));
        }
        if (0 !== $this->unread) {
            $why[] = \sprintf('Écritures que la préparation ne reprend pas, ou pas en entier (%s) : %s €.', $this->named(), self::euros($this->unread));
        }
        if (0 !== $this->typed) {
            $why[] = \sprintf('Déclaration différente du calcul depuis les écritures : %s €.', self::euros($this->typed));
        }

        return $why;
    }

    /**
     * Where to look for the gap, without the amount expected nor what would give it back.
     *
     * @return list<string>
     */
    public function hints(): array
    {
        $hints = [];
        if (0 !== $this->unread) {
            $hints[] = \sprintf('La préparation ne reprend pas, ou pas en entier : %s. Ouvrez ces écritures et corrigez-les.', $this->named());
        }
        if (0 !== $this->typed) {
            $hints[] = \sprintf('Votre déclaration ne suit pas les écritures du mois : relisez %s, puis %s.', \count($this->lines) > 1 ? 'les lignes '.implode(', ', $this->lines) : 'la ligne '.implode('', $this->lines).' et celles qu’elle totalise', $this->where);
        }

        return $hints;
    }

    private function named(): string
    {
        $more = \count($this->documents) - self::NAMED;

        return implode(', ', \array_slice($this->documents, 0, self::NAMED)).($more > 0 ? \sprintf(' et %d autre%s', $more, $more > 1 ? 's' : '') : '');
    }

    private static function euros(int $cents): string
    {
        // Whole cents, never a float (review 3.9).
        return FrenchFormat::amount(Money::cents($cents));
    }
}
