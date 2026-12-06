<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

/** `provident`, `branch_regime: false` (3222): no branch scheme, the dossier's own contracts. */
final readonly class ProvidentClause
{
    public function __construct(
        public bool $branchRegime,
        public string $companyContract,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(ClauseValue::boolean($fields['branch_regime']), ClauseValue::text($fields['company_contract']));
    }
}
