<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Exercise;
use App\Enum\Tax\FiscalDeadlineState;

/**
 * A payment of corporate tax the simulated portal receives (step 3.7a): an instalment (relevé 2571,
 * `rank` 1 to 4) or the balance of an exercise (relevé 2572), with its due date, its amount in whole
 * euros (null when the calculation is not shown: « Aucun filet »), its pièce, the entries of that pièce
 * and where it stands at the dossier's date. It is paid once an entry of its pièce stands in the books,
 * whoever wrote it.
 *
 * @phpstan-type Entries array{entries: list<Entry>, standing: list<Entry>}
 */
final readonly class CorporateTaxSlip
{
    /** @param Entries $written */
    public function __construct(
        public Exercise $exercise,
        public ?int $rank,
        public \DateTimeImmutable $opensOn,
        public \DateTimeImmutable $dueOn,
        public ?int $amount,
        public string $document,
        public array $written,
        public int $paidCents,
        public ?\DateTimeImmutable $paidOn,
        public FiscalDeadlineState $state,
        public string $basis = '',
    ) {
    }

    public function isBalance(): bool
    {
        return null === $this->rank;
    }

    public function form(): string
    {
        return $this->isBalance() ? '2572' : '2571';
    }

    /** The slip's key in an address: `ac1`…`ac4` or `balance`. */
    public function key(): string
    {
        return $this->isBalance() ? 'balance' : 'ac'.$this->rank;
    }

    public function label(): string
    {
        return $this->isBalance()
            ? 'Solde de l’IS de l’exercice '.$this->exercise->getCode()
            : match ($this->rank) {
                1 => 'Premier acompte',
                2 => 'Deuxième acompte',
                3 => 'Troisième acompte',
                default => 'Quatrième acompte',
            }.' d’IS '.$this->exercise->getCode();
    }

    public function isPaid(): bool
    {
        return [] !== $this->written['standing'];
    }
}
