---
title: Une mission sur Sage
summary: "Faire faire une mission dans Sage et la corriger dans Peyra : préparer le dossier Sage, donner la mission, recevoir les exports des étudiants, régler les correspondances, corriger."
section: partager-et-ailleurs
order: 5
---

Vos étudiants saisissent dans Sage 100 Comptabilité ou Sage 50, puis **exportent le fichier des écritures comptables (FEC)** de leur dossier et le déposent dans Peyra. Peyra lit ce fichier, le rapproche du dossier de la mission et la correction compare, comme pour une mission faite dans Peyra. Seul le FEC est lu. Ce qui est dit de Sage vient de fils de sa communauté d’utilisateurs, cités en lien et non essayés : vérifiez les menus sur votre version.

## Préparer le dossier Sage

Un conseil, pas une condition. Pour que les codes concordent, partez du dossier modèle de la mission : **Comptabilité › Paramètres comptables** (**Plan de comptes** et **Tiers**, bouton **Exporter**) et **Immobilisations et clôture › Clôture › FEC** (**Télécharger le FEC**).

- Dans Sage 100, l’import se ferait par le modèle « Import FEC.ema ». Si les comptes de votre FEC ont six chiffres, réglez la longueur des comptes du dossier Sage à six, sans quoi Sage répondrait « La longueur du compte est incorrecte » ([fil de la communauté](https://communityhub.sage.com/fr/sage-100/f/discussion-generale/270253/import-fec/649674)).
- Dans Sage 50, l’import paramétrable proposerait « Import FEC (tabulation) » ou « Import FEC (trait vertical) » ([fil de la communauté](https://communityhub.sage.com/fr/sage-50/f/discussion-generale/261212/probleme-importation-fichier-fec)).

## Créer et donner la mission

Créez la mission sur le dossier modèle ([première mission](premiere-mission.md)) et cochez, dans l’onglet **Général**, **Mission réalisée sur Sage**. Ce choix ne se change plus une fois la mission donnée. Ses tâches sont déclarées par l’étudiant, qui lit ses pièces dans sa copie Peyra. Donnez-la comme toute mission : **le dépôt vaut rendu**, il n’y a pas de « Rendre la mission ».

![L’onglet Général d’une mission réalisée sur Sage, avec la case cochée et l’onglet Correspondances Sage](sage-mission.png)

## Ce que l’étudiant exporte et dépose

Dans Sage 100, l’export se ferait par **Fichier › Exporter › Format Trésorerie Sage, Ciel et FEC**, puis « Fichier des Ecritures Comptables » ([fil de la communauté](https://communityhub.sage.com/fr/sage-100/f/discussion-generale/153874/export-fichier-fec)). Le menu de Sage 50 n’a pas pu être vérifié : l’étudiant y cherche le fichier des écritures comptables (FEC). Il dépose le fichier (.txt ou .csv, dix mégaoctets au plus, dix mille écritures au plus) par **Déposer mon export Sage**, autant de fois qu’il veut jusqu’à l’échéance : le dernier compte.

Un fichier qui n’est pas un FEC ou qui est d’un autre exercice est refusé tout de suite, avec une phrase qui dit quoi faire dans Sage. Sinon le **dépôt** se fabrique : un dossier en lecture seule, la copie de l’étudiant plus les écritures de Sage.

## Déposer pour un étudiant ou pour la classe

Dans le suivi et dans la liste de la correction, **Déposer pour l’étudiant** dépose son fichier à sa place. **Déposer les exports Sage** prend toute la classe d’un coup, un fichier par étudiant : Peyra devine l’étudiant d’après le nom du fichier, **Lire les fichiers** les lit, puis vous confirmez ligne à ligne avec **Déposer**. Un nouvel envoi remplace un lot en attente.

![Déposer les exports Sage de toute la classe](sage-lot.png)

## Les correspondances

Sage n’emploie pas toujours les codes du dossier : comptes à huit chiffres (60140000 pour 601400), journal « AC » pour « ACH ». Peyra propose pour chaque code une correspondance et l’applique sans rien attendre. Un compte, un tiers ou un journal créé par l’étudiant dans Sage est créé dans le dépôt. Dans l’onglet **Correspondances Sage**, vous voyez chaque code, ce que la règle propose et le nombre de dépôts concernés ; **Imposer** en choisit une autre, pour tous les dépôts suivants, et **Réimporter** refait ceux déjà reçus.

![Les correspondances Sage d’une mission](sage-correspondances.png)

## Ce que la correction compare

La correction lit le dernier dépôt de chaque copie et compare **les écritures** au corrigé : mêmes écarts, mêmes tolérances, même publication ([correction par comparaison](correction-par-comparaison.md)). Le corrigé peut s’importer d’un export Sage (**Importer le corrigé depuis Sage**, onglet Corrigé). Une copie sans dépôt n’est pas comparée.

Une écriture que Peyra ne peut pas tenir (par exemple non équilibrée) est écartée et nommée, puis comptée manquante. Le traitement des pièces dans Peyra, les requêtes SQL et la liasse ne se comparent pas.

![La correction d’une copie : le dépôt Sage, l’écriture écartée, les écarts](sage-correction-copie.png)

## La paie

Peyra ne lit ni bulletin, ni journal de paie, ni DSN de Sage. D’après un fil de la communauté ([lien](https://communityhub.sage.com/fr/sage-100-paie-rh/f/discussion-generale/265231/mise-a-jour-de-la-comptabilite-sur-sage-paie)), la paie de Sage n’est pas liée à sa comptabilité : l’étudiant génère le fichier d’écritures et l’importe. Elles figurent alors dans le FEC et sont comparées comme les autres, mais seulement par leurs écritures.

Pour articuler une séance sur un autre outil : [Pennylane](seance-pennylane.md), [Silae](seance-silae.md), [Odoo](seance-odoo.md).
