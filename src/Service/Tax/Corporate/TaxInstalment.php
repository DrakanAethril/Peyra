<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

/** An instalment of corporate tax (relevé 2571): its rank, its due date, its amount in whole euros and the tax of reference it was worked out on. */
final readonly class TaxInstalment
{
    public function __construct(
        public int $rank,
        public \DateTimeImmutable $dueOn,
        public int $amount,
        public string $basis,
    ) {
    }
}
