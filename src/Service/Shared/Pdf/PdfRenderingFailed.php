<?php

declare(strict_types=1);

namespace App\Service\Shared\Pdf;

/**
 * Gotenberg did not answer, or answered something that is not a PDF. The page says « Le document
 * n’a pas pu être produit » and that nothing saved is lost (App\EventListener\UnavailableServiceListener).
 */
final class PdfRenderingFailed extends \RuntimeException
{
}
