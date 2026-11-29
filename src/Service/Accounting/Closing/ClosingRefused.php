<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

/** A closing refused: every reason, in words (step 3.8). Nothing was written. */
final class ClosingRefused extends \DomainException
{
    /** @param list<string> $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(implode(' ', $reasons));
    }
}
