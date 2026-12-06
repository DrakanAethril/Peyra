<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/**
 * The size of the dossier's company as the e-invoicing calendar reads it (lot 6, step 6.3a): a large
 * company or an ETI issues electronic invoices and enters the e-reporting from 01/09/2026, a PME or a
 * micro-entreprise by 01/09/2027 at the latest (FAQ DGFiP 5.1). Its value is the path of the dated
 * values `fiscal.einvoicing.issuing_from` and `fiscal.einvoicing.ereporting_from`.
 */
enum CompanySize: string
{
    case Small = 'small';
    case Large = 'large';

    public function label(): string
    {
        return match ($this) {
            self::Small => 'PME ou micro-entreprise',
            self::Large => 'Grande entreprise ou ETI',
        };
    }
}
