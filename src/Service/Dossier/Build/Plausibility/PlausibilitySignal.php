<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Enum\Dossier\PlausibilityLevel;

/** One thing the plausibility report points at: a stable code, its degree, the sentence and where it was seen (a month, a document path). */
final readonly class PlausibilitySignal
{
    public function __construct(
        public string $code,
        public PlausibilityLevel $level,
        public string $message,
        public ?string $month = null,
        public ?string $path = null,
    ) {
    }

    /** @return array{code: string, level: string, message: string, month: ?string, path: ?string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'level' => $this->level->value, 'message' => $this->message, 'month' => $this->month, 'path' => $this->path];
    }
}
