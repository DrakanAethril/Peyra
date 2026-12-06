<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/** A note of the document (BG-1): its text (BT-22) and its subject code (BT-21: REG, PMD, PMT, AAB…). */
final readonly class CiiNote
{
    public function __construct(
        public string $content,
        public ?string $subject,
    ) {
    }
}
