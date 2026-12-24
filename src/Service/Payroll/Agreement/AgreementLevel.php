<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/**
 * A level of a collective agreement's grid: a stable code, its category, its label and its coefficient (when it has one).
 * `becomes` (2216, « période d'accueil »): the level that follows after so many months, fewer when it was given on a promotion
 * from the level named.
 *
 * @phpstan-type NextLevel array{level: string, after_months: int, after_promotion?: array{from: string, after_months: int}}
 */
final readonly class AgreementLevel
{
    /** @param NextLevel|null $becomes */
    public function __construct(
        public string $code,
        public string $category,
        public string $label,
        public ?int $coefficient,
        public ?array $becomes = null,
    ) {
    }
}
