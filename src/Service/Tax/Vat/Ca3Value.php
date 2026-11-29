<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/** The amounts of a line of the CA3, in whole euros; null where the line carries nothing. */
final readonly class Ca3Value
{
    public function __construct(public ?int $base = null, public ?int $tax = null)
    {
    }

    public function isEmpty(): bool
    {
        return (null === $this->base || 0 === $this->base) && (null === $this->tax || 0 === $this->tax);
    }

    /** @return array{base: ?int, tax: ?int} */
    public function toArray(): array
    {
        return ['base' => $this->base, 'tax' => $this->tax];
    }
}
