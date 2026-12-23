<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/** A month of the DES: its lines, one per customer, amounts in cents. */
final readonly class ServicesDeclarationMonth
{
    /**
     * @param list<array{name: string, vatNumber: ?string, amount: int, documents: list<array{entryId: int, document: string}>}> $rows
     */
    public function __construct(public \DateTimeImmutable $month, public array $rows, public int $total)
    {
    }
}
