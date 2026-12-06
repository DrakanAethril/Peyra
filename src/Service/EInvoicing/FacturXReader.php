<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Service\EInvoicing\Cii\CiiReadRefused;
use Atgp\FacturX\Reader;

/**
 * The XML a Factur-X carries (step 6.3c), read out of its PDF; the file is not checked here
 * (`CiiSchema` and `CiiInvoiceReader` do that). Only the library's `Reader` is used.
 */
final class FacturXReader
{
    /** @throws CiiReadRefused with the sentence to show, when the PDF carries no Factur-X */
    public function extract(string $pdf): string
    {
        if (!str_starts_with($pdf, '%PDF-')) {
            throw new CiiReadRefused('Ce fichier n’est pas un PDF.');
        }
        try {
            return new Reader()->extractXML($pdf, false);
        } catch (\Throwable) {
            throw new CiiReadRefused('Ce PDF n’est pas une Factur-X : il ne porte pas de fichier factur-x.xml.');
        }
    }
}
