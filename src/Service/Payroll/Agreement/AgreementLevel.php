<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/** A level of a collective agreement's grid: a stable code, its category, its label and its coefficient (when it has one). */
final readonly class AgreementLevel
{
    public function __construct(
        public string $code,
        public string $category,
        public string $label,
        public ?int $coefficient,
    ) {
    }
}
