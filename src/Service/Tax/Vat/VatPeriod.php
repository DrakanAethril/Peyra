<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Service\Shared\FrenchFormat;

/** A period a VAT return covers: a calendar month or quarter, cut by nothing (the return follows the calendar, not the exercise). */
final readonly class VatPeriod
{
    public function __construct(public \DateTimeImmutable $start, public \DateTimeImmutable $end)
    {
    }

    public function key(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function label(): string
    {
        if ($this->start->format('Y-m') === $this->end->format('Y-m')) {
            return ucfirst(FrenchFormat::period($this->start));
        }
        $quarter = intdiv((int) $this->start->format('n') - 1, 3) + 1;

        return (1 === $quarter ? '1er' : $quarter.'e').' trimestre '.$this->start->format('Y');
    }

    public function contains(\DateTimeImmutable $day): bool
    {
        return $day >= $this->start && $day <= $this->end;
    }
}
