<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * A student's electronic invoicing compared with the answer key (lot 6, step 6.3j2): the gaps, and how many things
 * the answer key expected in each part - invoices to deposit (`issued`), buyer's answers to give (`received`),
 * e-reporting periods to file (`filings`); and since step 12.2, when the answer key holds any, the invoices of before
 * the mission to cancel (`cancelled`), the 209 to send (`completed`), the payments to declare (`collected`). A thing is conforming when no gap counts against it.
 */
final readonly class EInvoicingComparison
{
    public const array PARTS = ['issued', 'cancelled', 'completed', 'collected', 'received', 'filings'];

    /**
     * @param list<EInvoicingGap>                                                                                          $gaps
     * @param array{issued: int, received: int, filings: int, cancelled?: int, completed?: int, collected?: int} $expected
     */
    public function __construct(
        public array $gaps,
        public array $expected,
    ) {
    }

    public function expectedCount(): int
    {
        return array_sum($this->expected);
    }

    public function conformingCount(): int
    {
        return array_sum(array_map($this->conforming(...), self::PARTS));
    }

    /** The expected things of a part (issued, received, filings) no gap counts against. */
    public function conforming(string $part): int
    {
        $faulty = [];
        foreach ($this->gaps as $gap) {
            if (null !== $gap->unit && str_starts_with($gap->unit, $part.'|')) {
                $faulty[$gap->unit] = true;
            }
        }

        return ($this->expected[$part] ?? 0) - \count($faulty);
    }

    /** The gaps on what the answer key did not hold: each a thing done wrong that no expected count holds. */
    public function extraCount(): int
    {
        return \count(array_filter($this->gaps, static fn (EInvoicingGap $gap): bool => null === $gap->unit));
    }

    /** @return list<EInvoicingGap> */
    public function gapsOf(string $part): array
    {
        $prefix = $part.'|';

        return array_values(array_filter($this->gaps, static fn (EInvoicingGap $gap): bool => str_starts_with($gap->unit ?? ('issued' === $part ? $prefix : ''), $prefix)));
    }
}
