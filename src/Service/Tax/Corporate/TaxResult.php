<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

/**
 * The 2058-A, 2058-B and 2058-C as TaxResultCalculator completes them: every case's value in whole
 * euros, by code - the lines as given, the sub-totals, the totals, the results and the follow-up of
 * the deficits.
 */
final readonly class TaxResult
{
    /** @param array<string, int> $values code => euros */
    public function __construct(
        private CorporateTaxForms $forms,
        public array $values,
    ) {
    }

    public function value(string $code): int
    {
        return $this->values[$code] ?? 0;
    }

    /** A role of the 2058-A's result (CorporateTaxForms::RESULT_ROLES): « taxable », « to_carry »… */
    public function result(string $role): int
    {
        return $this->value(($this->forms->result[$role] ?? throw new \LogicException(\sprintf('No result role « %s ».', $role)))->code);
    }

    /** A role of the 2058-B's frame I (CorporateTaxForms::LOSS_ROLES). */
    public function loss(string $role): int
    {
        return $this->value(($this->forms->losses[$role] ?? throw new \LogicException(\sprintf('No deficit role « %s ».', $role)))->code);
    }

    public function taxableProfit(): int
    {
        return $this->result('taxable');
    }

    /** The 2058-C balances: what is allocated equals what was to allocate. */
    public function allocationBalances(): bool
    {
        return $this->value($this->forms->originsTotal->code) === $this->value($this->forms->allocationsTotal->code);
    }
}
