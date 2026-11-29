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
 */
final readonly class VatCheck
{
    /** @param list<string> $lines the CA3 lines the declared amount is read on */
    public function __construct(
        public string $label,
        public array $lines,
        public int $accounting,
        public int $declared,
        public int $unread,
        public int $rounding,
        public int $typed,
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
            $why[] = \sprintf('Écritures que la préparation n’a pas retenues (mises à part, sans code de TVA) : %s €.', self::euros($this->unread));
        }
        if (0 !== $this->typed) {
            $why[] = \sprintf('Déclaration différente du calcul depuis les écritures : %s €.', self::euros($this->typed));
        }

        return $why;
    }

    private static function euros(int $cents): string
    {
        // Whole cents, never a float (review 3.9).
        return FrenchFormat::amount(Money::cents($cents));
    }
}
