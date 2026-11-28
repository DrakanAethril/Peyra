<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Shared\Pdf\PdfMemo;

/**
 * The suite's memory of the PDFs Gotenberg made, kept in this process across the kernels its
 * tests boot (a static, never a file: ParaTest's processes share the project's directory): the
 * demonstration's fourteen pièces are converted once per process, not at every installation.
 * Keyed by the hash of the very HTML posted, so a changed template is converted again.
 */
final class InMemoryPdfMemo implements PdfMemo
{
    /** @var array<string, string> */
    private static array $pdfs = [];

    public function get(string $key): ?string
    {
        return self::$pdfs[$key] ?? null;
    }

    public function keep(string $key, string $pdf): void
    {
        if (\count(self::$pdfs) >= 200) {
            self::$pdfs = [];
        }
        self::$pdfs[$key] = $pdf;
    }
}
