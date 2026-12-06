<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/** An XML CiiInvoiceReader cannot read: its message is the French sentence to show. */
final class CiiReadRefused extends \RuntimeException
{
}
