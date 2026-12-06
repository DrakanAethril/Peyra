<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\AgreementClauseType;
use App\Service\Regulatory\RegulatoryFileEntry;

/** One clause of a convention's file: a dated regulatory entry of the domain `agreement`, and its type. */
final readonly class AgreementFileEntry
{
    public function __construct(
        public AgreementClauseType $clause,
        public RegulatoryFileEntry $entry,
    ) {
    }
}
