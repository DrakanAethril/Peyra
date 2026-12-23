---
title: "Banque et lettrage, du relevé à l’état de rapprochement"
summary: "D’où vient le relevé, que faire d’une ligne sans écriture, comment valider le rapprochement, et à quoi sert le lettrage."
section: comptabilite-et-paie
order: 2
---

Le rapprochement compare le relevé de la banque au compte 512. Le lettrage relie, sur un compte de tiers, les factures à leurs règlements.

## D’où vient le relevé ?

Les dossiers modèles en ont déjà. Pour en fabriquer un dans l’un de vos dossiers modèles : **Pièces**, onglet **Relevés**, choisissez le **Dossier modèle** et le journal de banque, puis **Générer le relevé**. Dans un dossier, **Banque**, **Relevés**, **Importer un relevé** lit un fichier CSV. Un relevé ne se supprime que s’il est encore **À rapprocher** et sans ligne pointée.

## Pointer le relevé

1. Ouvrez **Banque**, puis **Rapprochement**.
2. Choisissez une ligne du relevé et l’écriture qui lui répond : Espace sur l’une, Tab, Espace sur l’autre. Les montants doivent tomber juste au centime.
3. Les lignes pointées portent **Pointé** et une lettre.

En **Guidé**, Peyra propose des pointages : **Pointer les propositions**.

Pour un sujet prêt, avec le relevé de mars à rapprocher : la mission livrée « Épreuve blanche E42 : clôture de mars ».

## Une ligne du relevé sans écriture

Elle porte **À comptabiliser**. Sélectionnez-la, puis :

- **Saisir moi-même** : la saisie du journal de banque ;
- **Créer le règlement** : pour une facture ;
- **Créer une règle** : pour un libellé qui revient, comme des frais bancaires.

En **Guidé** et en **Contrôles bloquants**, Peyra peut aussi **Générer l’écriture**.

![Un rapprochement en cours : les lignes à traiter et l’état](banque-rapprochement.png)

## Justifier l’écart et valider

L’**État de rapprochement** part du solde du compte et du solde du relevé, ajoute ce qui reste à comptabiliser, les paiements non débités et les encaissements non crédités. **Écart après justification** doit être à 0,00.

**Valider le rapprochement** est refusé en **Guidé** et en **Contrôles bloquants** s’il reste un écart ou une ligne ni pointée ni comptabilisée. En **Avertissements**, il est accepté avec un avertissement. **Éditer l’état** l’imprime. **Rouvrir le rapprochement** permet de reprendre ; si le relevé suivant est validé, rouvrez-le d’abord.

## Les règlements

**Nouvel encaissement** ou **Nouveau décaissement** propose les factures à régler. Un règlement saisi sans facture reste au compte du tiers jusqu’au lettrage. Il se supprime tant que rien n’est validé ni remis en banque.

Dans **Proposition de paiement**, seules les factures **Bon à payer** partent au virement. Un fournisseur qui a un règlement non lettré est signalé : le payer risque un double paiement, refusé aux deux premiers niveaux.

![La proposition de paiement : les factures à approuver](banque-proposition.png)

## Lettrer

1. **Comptabilité**, **Consultation**, onglet **Lettrage** : choisissez le compte ou le tiers.
2. Cochez des débits et des crédits validés, puis **Lettrer**.
3. Pour revenir : **Défaire le lettrage** suivi de sa lettre.

Le lettrage partiel n’est permis qu’en **Avertissements** et **Aucun filet**. Une facture lettrée en partie reste dans les factures à régler, pour ce qui n’est pas encore payé ; lettrée en entier, elle n’y figure plus. Un lettrage ne se défait plus si le mois de l’une de ses lignes est clos.

![Le lettrage d’un compte de tiers](banque-lettrage.png)

Voir aussi [Saisir, valider, corriger](saisir-valider-corriger.md), [La TVA](tva-debits-encaissements-etranger.md) et [P1](processus-p1.md).
