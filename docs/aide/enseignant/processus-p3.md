---
title: P3 · Gestion des obligations fiscales
summary: "La mission type de la TVA du mois : préparer la CA3, la déposer sur le portail simulé, liquider, puis passer à l’impôt sur les sociétés."
section: les-sept-processus
order: 3
---

## Ce que couvre ce processus

P3 regroupe A3.1 (veille fiscale), A3.2 (opérations relatives à la TVA), A3.3 (impôts directs) et A3.4 (cas particuliers et autres impôts). Il se joue dans le module **Fiscalité**, dont les onglets sont **Déclarations de TVA**, **Réglages de TVA**, **Impôt sur les sociétés**, **Liasse fiscale**, **Échéancier fiscal** et **Portail fiscal**. Le portail est une simulation : rien n’est transmis à l’administration.

## La mission type : « TVA du mois »

Cette mission est livrée avec Peyra, corrigé compris : **Bibliothèque**, onglet **Missions**, **Bibliothèque commune**. Donnez-la telle quelle, ou dupliquez-la pour l’adapter. Elle se joue sur **Vasseur, exercice 2026**, daté du 31 décembre 2026. Elle vise A3.2.

- **Tâches** : **Préparer la déclaration**, **Établir la CA3**, **Liquider la TVA** (cochée quand le brouillard est vide) et **Contrôler l’échéancier**.
- **Pièces** : aucune. Les écritures de décembre sont déjà dans le dossier, et les onze CA3 précédentes sont déposées et payées.
- **Modules ouverts** : **Comptabilité** et **Fiscalité**.
- **Niveau d’assistance** : **Avertissements**, comportement **Proposer**. L’étudiant remplit alors la CA3 lui-même ; Peyra ne la calcule pour lui qu’en **Guidé** : voir [Le niveau d’assistance, écran par écran](niveau-d-assistance.md).

Trois autres missions livrées font travailler les cas particuliers : « La TVA sur les encaissements » (Expertise Trois Rivières), « Prestations à l’étranger » (Alvéole Ingénierie) et « Ticket Z, taxe de séjour et TVA de mars » (Auberge des Hautes-Fourmes : trois taux et une commission autoliquidée), chacune sur la TVA de mars. Voir [La TVA sur les débits, sur les encaissements et avec l’étranger](tva-debits-encaissements-etranger.md).

Le parcours de l’étudiant suit les quatre étapes de la page du mois : **Préparation** (les bases et taxes par code de TVA, et les écritures mises à part, dont la TVA n’est pas déclarée tant qu’elles ne sont pas corrigées), **Cadrage et CA3** (la déclaration ligne par ligne et son rapprochement avec la comptabilité), **Télédéclaration** (le dépôt sur le portail, refusé tant que le dossier est en décembre : [avancez sa date](points-de-restauration.md#changer-la-date-du-dossier) en janvier 2027) et **Liquidation** (l’écriture de liquidation, pièce TVA-2026-12).

![La préparation de la TVA de décembre dans le dossier d’un étudiant](p3-tva.png)

## Ce que la correction compare

- **Les écritures** : ici, la liquidation de la TVA de décembre (comptes 445710, 445660 et 445510, avec son arrondi au compte 658000). Une écriture que le corrigé n’attend pas, par exemple les dotations, est signalée **Écriture en trop**.
- **La déclaration déposée** : dans l’onglet **Déclarations** de la classe, chaque dépôt a son bouton **Corriger**. Il met la CA3 déposée à côté de celle que donnent les écritures du dossier aujourd’hui ; un écart est en rouge.
- **La liasse**, si l’étudiant l’a déposée : case par case, seules les cases qui diffèrent sont listées.

![Les déclarations de TVA déposées par la classe](p3-declarations-classe.png)

## L’impôt sur les sociétés

Avec la mission d’inventaire ([P2](processus-p2.md)), l’étudiant détermine le résultat fiscal dans **Impôt sur les sociétés** (**2058-A**, **2058-B**, **2058-C**, **Calcul de l’IS**, **Acomptes et solde**). Chaque ligne se saisit en euros entiers, avec sa justification ; une ligne qui ne reprend pas la comptabilité est signalée. Selon le niveau, les cases de la liasse sont préremplies depuis les livres ; à **Aucun filet**, l’étudiant les remplit toutes.

![L’impôt sur les sociétés dans le dossier d’un étudiant](p3-impot-societes.png)

## Pour construire la vôtre

Créez la mission sur le dossier modèle daté de la fin du mois voulu, cochez **Fiscalité**, puis jouez-la dans le dossier du corrigé avant de l’enregistrer : voir [Créer votre première mission](premiere-mission.md) et [Produire le corrigé](corrige-et-tolerances.md). Le régime se règle dans **Réglages de TVA** : **Réel normal · mensuel**, **Réel normal · trimestriel** ou **Franchise en base**. Le réel simplifié (CA12) n’est pas proposé.
