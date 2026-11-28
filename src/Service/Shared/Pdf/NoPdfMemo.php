<?php

declare(strict_types=1);

namespace App\Service\Shared\Pdf;

/** Every conversion asked of Gotenberg again: what the application does. */
final readonly class NoPdfMemo implements PdfMemo
{
    public function get(string $key): ?string
    {
        return null;
    }

    public function keep(string $key, string $pdf): void
    {
    }
}
