---
title: P7 · Fiabilisation de l’information et système d’information comptable
summary: "La mission type du requêteur SQL et des contrôles : interroger la base du dossier, joindre ses requêtes à la mission, lire les anomalies."
section: les-sept-processus
order: 7
---

## Ce que couvre ce processus

P7 comprend A7.1 (recherche d’information), A7.2 (gestion des informations de l’organisation) et A7.3 (qualité du système d’information). Il se joue dans le module **Système d’information** : **Société**, **Requêteur SQL**, **Contrôles**, **Flux d’information**, **Piste d’audit**, **Journal des accès**, **Utilisateurs et droits** et **Points de restauration**. Ce module reste ouvert à l’étudiant quelle que soit la mission.

## La mission type : « Requêtes SQL sur le dossier »

Cette mission est livrée avec Peyra, corrigé compris : **Bibliothèque**, onglet **Missions**, **Bibliothèque commune**. Donnez-la telle quelle, ou dupliquez-la pour l’adapter. Elle se joue sur **Vasseur, à-nouveaux 2026**, daté du 31 mars 2026. Elle vise A7.1, A7.2 et A1.4 (le risque client).

- **Pièces** : aucune. La base est celle du dossier, exercice 2025 compris : l’énoncé demande de ne retenir que 2026.
- **Tâches** : **Clients les plus exposés**, **Factures échues non réglées** et **Délai moyen de paiement** se cochent d’elles-mêmes dès qu’une requête SQL y est jointe ; **Relances et délai légal** est cochée par l’étudiant.
- **Modules ouverts** : **Comptabilité**.
- **Niveau d’assistance** : **Avertissements**, comportement **Proposer**.

Dans le **Requêteur SQL**, l’étudiant lit le **Schéma des données** (treize tables : **compte**, **journal**, **tiers**, **ecriture**, **ligne_ecriture**, **facture**, **reglement**, **salarie**, **bulletin**…), écrit sa requête, l’exécute (Ctrl Entrée), puis l’enregistre (F10) en choisissant la tâche dans **Joindre à la mission**. Le requêteur est en **Lecture seule**, **Exporter en CSV** sort le résultat et **Télécharger la base** donne la base entière pour la travailler hors de Peyra. Une requête qui ne finit pas est arrêtée au bout de dix secondes : l’écran dit pourquoi et le texte de l’étudiant reste dans l’éditeur.

![Le requêteur SQL sur la base du dossier](p7-requeteur.png)

## Ce que la correction compare

Pour chaque tâche à requête, Peyra compare le **résultat** de la requête jointe à celui de la requête du corrigé, exécutée sur la base du même dossier. Il n’y a donc pas une seule bonne requête : deux écritures différentes qui rendent le même résultat sont justes. Quand la requête du corrigé trie, l’ordre compte. La copie affiche **Même résultat que la requête du corrigé**, ou, dessous, le **Résultat attendu** et le **Résultat rendu**. Une tâche sans requête jointe est signalée par **Aucune requête jointe à la tâche**.

Le résultat comparé est celui que le navigateur de l’étudiant a obtenu : lisez toujours la requête à côté du résultat.

![La correction d’une copie : requête et résultat du corrigé, requête et résultat de l’étudiant](p7-correction-requetes.png)

Pour fixer le corrigé d’une mission à vous, jouez-la dans le dossier du corrigé : joignez votre requête à chaque tâche comme le fait l’étudiant, puis enregistrez le corrigé : voir [Produire le corrigé](corrige-et-tolerances.md).

## Les contrôles de cohérence

Une autre mission, plus courte, fait ouvrir **Contrôles** et cliquer sur **Lancer les contrôles** : comptes anormalement soldés, tiers anormalement soldés, numérotation des écritures validées, séquences de pièces, TVA cohérente avec les bases, tiers en double. Chaque anomalie renvoie à l’écriture ou au compte à ouvrir. Les contrôles relisent la comptabilité et ne corrigent rien : à l’étudiant de corriger, puis de relancer. Le dossier **Vasseur, exercice 2026** en compte trois ; l’une est un compte de congés payés (641200) au solde créditeur.

![Les contrôles de cohérence d’un dossier](p7-controles.png)

**Flux d’information** montre d’où viennent les écritures de l’exercice, module par module, et **Piste d’audit** garde la trace de chaque geste.
