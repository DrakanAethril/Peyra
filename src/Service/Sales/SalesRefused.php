<?php

declare(strict_types=1);

namespace App\Service\Sales;

/**
 * A commercial document's validation refused at the last moment (review 2.12a): read again under
 * its lock, the document was no longer a draft, or another document of its type had been numbered
 * at a later date in between. Nothing is written.
 */
final class SalesRefused extends \RuntimeException
{
}
