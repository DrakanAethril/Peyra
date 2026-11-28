<?php

declare(strict_types=1);

namespace App\Service\Analytics;

/** A ventilation read: its shares in the order typed, or the sentence that says why it is not one. */
final readonly class AnalyticSpecResult
{
    /** @param list<AnalyticShare> $shares */
    public function __construct(
        public array $shares,
        public ?string $error = null,
    ) {
    }

    public static function refused(string $error): self
    {
        return new self([], $error);
    }

    public function isEmpty(): bool
    {
        return [] === $this->shares;
    }
}
