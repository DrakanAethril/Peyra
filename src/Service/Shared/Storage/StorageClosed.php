<?php

declare(strict_types=1);

namespace App\Service\Shared\Storage;

/** A write to the documents storage asked while a rehearsal runs (StorageGate). */
final class StorageClosed extends \RuntimeException
{
}
