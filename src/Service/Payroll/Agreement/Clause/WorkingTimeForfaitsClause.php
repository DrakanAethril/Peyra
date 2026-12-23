<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

/**
 * `working_time_forfaits` (1486): the ways the convention organises the working time, one of which the terms of a
 * contract name (EmploymentTerms::getWorkingTimeModality()).
 */
final readonly class WorkingTimeForfaitsClause
{
    /** @param array<string, WorkingTimeModality> $modalities by code, in the file's order */
    public function __construct(public array $modalities)
    {
    }

    public static function read(mixed $value): self
    {
        $modalities = [];
        foreach (ClauseValue::map($value) as $node) {
            $modality = WorkingTimeModality::read($node);
            $modalities[$modality->code] = $modality;
        }

        return new self($modalities);
    }

    public function modality(?string $code): ?WorkingTimeModality
    {
        return null === $code ? null : $this->modalities[$code] ?? null;
    }
}
