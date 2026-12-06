<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/** Which way an electronic invoice went through the simulated platform (lot 6, step 6.3d): issued by the dossier's company, or received by it (step 6.3f). */
enum EInvoiceDirection: string
{
    case Issued = 'issued';
    case Received = 'received';

    public function label(): string
    {
        return match ($this) {
            self::Issued => 'Émise',
            self::Received => 'Reçue',
        };
    }
}
