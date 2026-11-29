<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

/** A computed case of a 2058 form - a total, a result -: its code and its label, from the millésime. */
final readonly class TaxFormBox
{
    public function __construct(public string $code, public string $label)
    {
    }
}
