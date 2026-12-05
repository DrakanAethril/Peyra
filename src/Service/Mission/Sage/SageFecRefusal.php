<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * Why a file handed over as a Sage export cannot be read at all (lot 8, step 8.1): one French
 * sentence that says what to do in Sage, and the line of the file it is about when there is one.
 */
final readonly class SageFecRefusal
{
    public function __construct(
        public string $message,
        public ?int $line = null,
    ) {
    }
}
