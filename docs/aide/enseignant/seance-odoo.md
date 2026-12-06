---
title: Une séance sur Odoo
summary: "Articuler une séance sur Odoo et une séance sur Peyra : factures fournisseurs, comptabilisation, rapprochement bancaire. Ce qui se ressemble, ce qui diffère, quoi faire faire."
section: partager-et-ailleurs
order: 4
---

Odoo est un progiciel de gestion intégré, libre et modulaire : la comptabilité n’en est qu’une application parmi d’autres. Peyra se concentre sur le métier de la comptabilité et de la gestion, avec des dossiers inventés et une correction. Ce qui est dit d’Odoo vient de sa documentation publique, citée en lien. Elle change selon la version : ouvrez celle de votre installation.

## Ce qui se ressemble

La documentation d’Odoo 19 décrit des [factures fournisseurs](https://www.odoo.com/documentation/19.0/applications/finance/accounting/vendor_bills.html) créées à la main, déposées en PDF ou reçues par courriel. À la confirmation, la facture passe de brouillon à **Posted** (comptabilisée) et génère une écriture ; une fois confirmée, elle ne se modifie plus sans la remettre en brouillon. Sa page sur le [rapprochement bancaire](https://www.odoo.com/documentation/19.0/applications/finance/accounting/bank/reconciliation.html) explique que l’outil essaie d’abord un appariement automatique (libellé, montant, tiers), puis laisse l’utilisateur finir à la main, avec des **modèles de rapprochement** pour les cas récurrents comme les frais bancaires.

Peyra fait travailler les mêmes idées :

- **Pièces** puis **Achats et stocks** : la facture est comptabilisée ou écartée, avec son écriture ;
- une écriture est d’abord un **brouillard**, qu’on **valide** ensuite : validée, elle ne se modifie plus ;
- **Banque › Rapprochement** met le relevé en regard de la comptabilité ; **Règles d’affectation** joue le rôle des modèles pour les libellés connus (frais de tenue de compte, carburant).

## Ce qui diffère

- **Le périmètre.** Odoo se paramètre et s’étend par applications. Peyra est un dossier d’entreprise prêt à l’emploi : on n’y choisit ni ses modules ni sa configuration comptable.
- **L’apprentissage.** Dans Peyra, la mission fixe les modules ouverts, le **niveau d’assistance** et la **date du dossier**, et la correction compare les soldes à votre corrigé.
- **Les erreurs.** Vous glissez des erreurs dans les pièces de Peyra pour qu’elles soient repérées ; un outil de production ne les prévoit pas.

## Une séquence en deux séances

1. **Séance sur Odoo.** Faites enregistrer une facture fournisseur, la confirmer, puis la rapprocher du paiement. Demandez de noter l’état de la facture à chaque étape.
2. **Séance sur Peyra.** Distribuez un dossier et la mission **Avril, de la pièce à l’écriture** ([P1](processus-p1.md)). Faites rapprocher ensuite le relevé de mars.
3. **Mise en commun.** Où la facture devient-elle une écriture ? Qu’est-ce qui l’empêche d’être modifiée ? Quelle règle a classé le frais bancaire, et laquelle faudrait-il ajouter ?

## Ce que Peyra ne fait pas

Peyra ne reproduit ni les écrans d’Odoo, ni sa configuration, ni ses applications de vente ou d’inventaire. Il ne conçoit pas une séance d’intégration à votre place et ne classe pas les outils entre eux : cette partie vous revient.

Si vos étudiants saisissent dans Sage, voir [Une mission sur Sage](mission-sur-sage.md).
