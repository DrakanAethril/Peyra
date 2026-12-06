<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Enum\EInvoicing\OperationCategory;

/**
 * The new mentions an invoicing document still lacks (lot 6, step 6.3a, pure): an invoice, a credit
 * note or a deposit invoice made out to a professional customer established in France carries the
 * customer's SIREN and the category of the operation (FAQ DGFiP 3.4). A private person or a customer
 * established abroad asks for neither: their invoice is not an electronic invoice (it is e-reported).
 * The option for VAT on debits is printed from the dossier's VAT settings and the delivery address is
 * optional: neither can be missing.
 *
 * What the faults do depends on the assistance level, asked by the caller (Assistance::runsControls(),
 * blocks()): G and B stop the validation, A warns, 0 says nothing.
 */
final class InvoiceMentions
{
    /**
     * @param bool    $invoicing      an invoice, a credit note or a deposit invoice
     * @param bool    $individual     the customer is a private person
     * @param ?string $country        the customer's country (ISO 3166, « FR »); null reads as France
     * @param ?string $siren          the SIREN on the customer's fiche
     * @param string  $customer       the customer's name, in the sentence
     *
     * @return list<string> one sentence per missing mention; empty when none is missing
     */
    public static function missing(bool $invoicing, bool $individual, ?string $country, ?string $siren, ?OperationCategory $category, string $customer): array
    {
        if (!$invoicing || $individual || !\in_array($country, [null, '', 'FR'], true)) {
            return [];
        }
        $missing = [];
        if (null === $siren || '' === trim($siren)) {
            $missing[] = \sprintf('Le SIREN du client %s manque sur sa fiche : c’est une mention obligatoire de la facture d’un client professionnel.', $customer);
        }
        if (null === $category) {
            $missing[] = 'Choisissez la catégorie de l’opération (livraison de biens, prestation de services, ou les deux) : c’est une mention obligatoire.';
        }

        return $missing;
    }
}
