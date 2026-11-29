<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

/**
 * The coherence controls of a dossier (lot 5, step 5.7, P7 « fiabilisation de l'information »), in
 * the order the screen runs them, each with the sentence that explains what it looks for (shown to
 * every student at level G: design-ux.md § 3.2 « chaque anomalie expliquée »).
 */
enum ControlKey: string
{
    case Balances = 'balances';
    case ThirdPartyBalances = 'third_party_balances';
    case Numbering = 'numbering';
    case Documents = 'documents';
    case Vat = 'vat';
    case Duplicates = 'duplicates';

    public function label(): string
    {
        return match ($this) {
            self::Balances => 'Comptes anormalement soldés',
            self::ThirdPartyBalances => 'Tiers anormalement soldés',
            self::Numbering => 'Numérotation des écritures validées',
            self::Documents => 'Séquences de pièces',
            self::Vat => 'TVA cohérente avec les bases',
            self::Duplicates => 'Tiers en double',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::Balances => 'Chaque compte a un sens normal : une caisse, un stock, une immobilisation, une charge sont débiteurs ; un capital, un amortissement, un emprunt, une dette, un produit sont créditeurs. Un solde de l’autre sens signale le plus souvent une erreur de sens ou de compte (une banque créditrice est un découvert, à vérifier).',
            self::ThirdPartyBalances => 'Un client doit à l’entreprise (solde débiteur), l’entreprise doit à un fournisseur (solde créditeur). Un client créditeur ou un fournisseur débiteur signale un règlement saisi deux fois, un avoir non imputé ou une facture oubliée.',
            self::Numbering => 'Les écritures validées sont numérotées sans trou, par journal et par exercice : c’est ce qui rend la comptabilité inaltérable.',
            self::Documents => 'Les factures émises sont numérotées en une suite continue, sans trou ni doublon (code de commerce) ; une même pièce ne s’enregistre qu’une fois dans un journal.',
            self::Vat => 'Dans les journaux d’achats et de ventes, la TVA d’une facture est sa base hors taxes multipliée par un des taux en vigueur. Un autre rapport signale une erreur de montant, de compte ou de taux.',
            self::Duplicates => 'Un même client ou fournisseur créé deux fois disperse ses factures et ses règlements entre deux comptes : son encours et ses relances deviennent faux.',
        };
    }
}
