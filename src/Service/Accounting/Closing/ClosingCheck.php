<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

/**
 * One line of the controls before a closing (step 3.8; design-ux.md § 4.8): what is checked, its state -
 * `passed`, `warning` or `blocking`, the states Px:Checks draws -, what was found, why it matters (level
 * G), and the screen that settles it (a route of the dossier and its query).
 */
final readonly class ClosingCheck
{
    /** @param array<string, string> $query */
    public function __construct(
        public string $label,
        public string $state,
        public string $text,
        public ?string $explanation = null,
        public ?string $route = null,
        public array $query = [],
    ) {
    }

    public function isBlocking(): bool
    {
        return 'blocking' === $this->state;
    }
}
