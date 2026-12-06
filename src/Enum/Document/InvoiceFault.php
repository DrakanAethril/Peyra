<?php

declare(strict_types=1);

namespace App\Enum\Document;

/**
 * A fault the generator puts into an invoice on request (step 2.1b, « pièces fautives »), besides
 * a missing mention (InvoiceMention): it is in the document itself, so its read data carry it too.
 * Never shown to a student: finding it is the exercise.
 */
enum InvoiceFault: string
{
    /** The supplier miscalculated the VAT of a rate: the totals follow the wrong VAT. */
    case VatMiscalculated = 'vat_miscalculated';

    /** The total including tax printed is not the sum of the others. */
    case WrongTotal = 'wrong_total';

    /** The invoice is addressed to another company. */
    case WrongRecipient = 'wrong_recipient';

    /** The pièce arrives twice in the inbox. */
    case Duplicate = 'duplicate';

    /**
     * The first line's unit price is not the order's (step 6.3f): its euros' units and tens swapped
     * (1 150,00 → 1 105,00), for the matching with the order (2.4). Asks for an order reference.
     */
    case OrderMismatch = 'order_mismatch';

    /**
     * A Factur-X addressed to another company (step 6.3f): its name, address and SIREN are another
     * dossier's, and only its electronic address routed it here - to refuse, motive DEST_ERR.
     */
    case OtherCompany = 'other_company';

    /**
     * Whether a Factur-X may carry it: a doublon (DOUBLON) and a total that is not the sum of the
     * others (BR-CO-15, CALCUL_ERR) would be rejected by the platform and never arrive (step 6.3l).
     */
    public function inFacturX(): bool
    {
        return self::Duplicate !== $this && self::WrongTotal !== $this;
    }

    /** Whether a PDF may carry it: another company's SIREN only matters to the platform's routing. */
    public function onPaper(): bool
    {
        return self::OtherCompany !== $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::VatMiscalculated => 'TVA mal calculée',
            self::WrongTotal => 'Total faux',
            self::WrongRecipient => 'Mauvais destinataire',
            self::Duplicate => 'Doublon : la pièce arrive deux fois',
            self::OrderMismatch => 'Prix différent de la commande',
            self::OtherCompany => 'Facture d’une autre société (Factur-X)',
        };
    }
}
