<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/** An account a case of the tax return reads, through its post of the financial statements: what it brings, in cents. */
final readonly class LiasseFeedSource
{
    public function __construct(
        public string $post,
        public string $postLabel,
        public string $number,
        public string $label,
        public int $cents,
    ) {
    }
}
