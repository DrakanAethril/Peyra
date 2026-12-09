<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Check;

/**
 * One line of a construction's automatic check (conception § 17.5.6): what it controls and what fails, in French; green
 * when nothing fails. A note says what green means when there was nothing to control (« Aucune paie »).
 */
final readonly class BuildCheckLine
{
    /** @param list<string> $faults */
    public function __construct(
        public string $code,
        public string $label,
        public array $faults,
        public ?string $note = null,
    ) {
    }

    public function isGreen(): bool
    {
        return [] === $this->faults;
    }

    /** @return array{code: string, label: string, green: bool, faults: list<string>, note: ?string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'label' => $this->label, 'green' => $this->isGreen(), 'faults' => $this->faults, 'note' => $this->note];
    }
}
