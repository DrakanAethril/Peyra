<?php

declare(strict_types=1);

namespace App\Service\Shared\Changelog;

final readonly class ReleaseEntry
{
    public function __construct(
        public ReleaseEntryType $type,
        public string $title,
        public string $detail,
    ) {
    }
}
