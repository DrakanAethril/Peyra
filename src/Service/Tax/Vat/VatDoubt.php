<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * What the cadrage cannot settle from the books alone (step 12.2): said beside the entry, never a gap and never a
 * refusal - the entry may be right. No sentence gives an amount: a student who must not read the tool's figures reads
 * them all the same.
 */
enum VatDoubt
{
    /** A receipt that moved no VAT, of an invoice the à-nouveaux brought while VAT was waiting there too. */
    case OpeningInvoice;
    /** A receipt that moved no VAT, not lettered, of a customer who owes several invoices, one at least with its VAT waiting. */
    case SeveralInvoices;
    /** A part of an invoice paid, another VAT moved than that part's. */
    case OtherVatMoved;
    /** Money given back to a customer, of the amount of a receipt that had made its VAT due. */
    case RejectedReceipt;
    /** A service whose VAT is collected when billed, by a company whose other services wait for their payment. */
    case CollectedWhenBilled;
    /** The VAT moved by an entry that names no customer, less than what the month's receipts left waiting. */
    case MovedApart;

    public function sentence(): string
    {
        return match ($this) {
            self::OpeningInvoice => 'règlement d’une facture de l’exercice précédent, sans passage de TVA. Si elle portait une prestation, sa TVA attend encore au 445800 et devient due.',
            self::SeveralInvoices => 'règlement sans passage de TVA d’un client qui doit plusieurs factures, dont une au moins a sa TVA au 445800. Lettrez-le avec la facture qu’il règle : le cadrage saura si une TVA est due.',
            self::OtherVatMoved => 'règlement d’une partie de facture : la TVA virée au 445710 n’est pas celle de cette partie. Comparez avec la facture.',
            self::RejectedReceipt => 'somme rendue à un client, du montant d’un encaissement qui avait viré sa TVA. Si c’est un règlement rejeté, la TVA revient du 445710 au 445800.',
            self::CollectedWhenBilled => 'prestation facturée avec sa TVA au 445710, alors que celle des autres prestations attend l’encaissement au 445800.',
            self::MovedApart => 'TVA virée au 445710 par une écriture sans client : elle ne couvre pas toute la TVA des encaissements du mois restée au 445800.',
        };
    }
}
