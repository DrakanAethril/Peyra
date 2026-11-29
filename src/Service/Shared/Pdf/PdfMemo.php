<?php

declare(strict_types=1);

namespace App\Service\Shared\Pdf;

/**
 * What PdfRenderer may keep of a conversion it already made, by the hash of the HTML it posted:
 * nothing anywhere but the test suite, whose demonstration prints the same pièces at every
 * installation (review 2.12a) - `App\Tests\Support\InMemoryPdfMemo`, `config/services.yaml`.
 */
interface PdfMemo
{
    public function get(string $key): ?string;

    public function keep(string $key, string $pdf): void;
}
