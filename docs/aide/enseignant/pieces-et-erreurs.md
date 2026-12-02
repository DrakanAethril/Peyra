---
title: Fabriquer des pièces et y glisser des erreurs
summary: Produire une facture d’achat, un avoir ou un ticket dans un dossier modèle, puis y glisser les erreurs que vos étudiants devront repérer.
section: premieres-ressources
order: 5
---

## Le générateur de pièces

Les pièces sont les documents qui arrivent dans la boîte de réception de l’étudiant : factures, avoirs, tickets. Le générateur les fabrique en PDF, avec les données lues qui les accompagnent.

1. Cliquez sur **Pièces** dans le menu, puis sur l’onglet **Générateur**.
2. Dans **Dossier modèle**, choisissez le modèle à compléter, puis cliquez sur **Ouvrir**.
3. Dans **Nature**, choisissez **Facture d’achat**, **Avoir fournisseur** ou **Ticket de caisse**.
4. Choisissez le **Fournisseur** dans la liste : il doit exister parmi les tiers du modèle. Donnez le **Numéro** et la **Date**. L’**Échéance** se calcule selon les conditions du fournisseur si vous la laissez vide.
5. Dans **Lignes**, tapez la **Désignation**, la **Quantité**, le **Prix unitaire HT** et le **TVA %** de chaque ligne. Une remise est une ligne à prix négatif.
6. Cliquez sur **Aperçu** : le PDF s’affiche tel que la pièce arrivera.
7. Cliquez sur **Générer**.

![Le générateur de pièces](pieces-generateur.png)

Le bloc **Anomalies volontaires** fait fabriquer la pièce défectueuse. **Mention manquante** retire une mention légale (numéro de facture, SIREN, numéro de TVA, date d’échéance, escompte, pénalités, indemnité de recouvrement). **Erreurs du fournisseur** ajoute une TVA mal calculée, un total faux ou un mauvais destinataire. Ces anomalies sont dans le document lui-même et ne sont jamais annoncées à l’étudiant.

Une fois générée, la pièce attend dans la boîte de réception du modèle, et l’écran de préparation s’ouvre. Une pièce que vous avez déjà en PDF se dépose dans la boîte de réception du dossier, avec **Déposer une pièce**.

## Glisser une erreur dans les données

À l’écran de préparation, le PDF est à gauche. À droite, deux cartes : **Données lues**, ce que Peyra a lu sur la pièce, et **Écriture proposée**, l’écriture qu’il en tire. Les valeurs justes y sont soulignées : cliquez sur celle qui doit devenir fausse.

1. Cliquez sur la valeur, par exemple un total, un compte ou le tiers.
2. Dans **Valeur fausse**, choisissez l’une des propositions, ou **Autre valeur** pour taper la vôtre.
3. Dans **Où l’erreur apparaît**, choisissez **Données lues et écriture**, **Données lues** ou **Écriture proposée**.
4. Cliquez sur **Glisser l’erreur**.

![La préparation d’une pièce, avec une erreur de compte déjà glissée](pieces-preparation.png)

L’en-tête compte les **Erreurs à repérer**, et la carte du même nom les liste avec, pour chacune, **Retirer l’erreur**. L’étudiant ne voit ni ces lignes ni leur nombre. Pour qu’il reçoive une facture deux fois, cliquez sur **Faire arriver la pièce deux fois (doublon)**.

**Voir comme l’étudiant** montre la pièce telle que l’étudiant la lira, avec ses données lues à contrôler.

## Ce que vous devez voir à la fin

La pièce figure dans **Pièces**, état **À traiter**. Dans l’onglet **Pièces** de la mission, la colonne **Erreurs à repérer** donne le nombre d’erreurs de chacune : voir [Créer votre première mission](premiere-mission.md).

Les relevés de banque se fabriquent de la même façon dans l’onglet **Relevés** de **Pièces** : **Générer le relevé**.

Un exemple complet, de la pièce à la correction : [P1 · Contrôle et traitement comptable des opérations commerciales](processus-p1.md).
