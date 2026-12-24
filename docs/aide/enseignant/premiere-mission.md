---
title: Créer votre première mission
summary: Donner un travail à faire sur un dossier distribué, avec l’énoncé, les tâches, les modules ouverts, le niveau d’assistance, puis la remise à la classe.
section: premieres-ressources
order: 7
---

## Ce qu’est une mission

Une mission est un travail donné sur un dossier : « traitez les factures d’avril ». Elle se joue sur les pièces du dossier modèle et se donne aux classes à qui vous avez distribué ce modèle. Elle fixe ce que l’étudiant voit, les contrôles qui l’accompagnent et les tâches qu’il coche.

## Partir d’une mission livrée

Vous n’êtes pas obligé de partir de zéro. Dans **Bibliothèque**, onglet **Missions**, la carte **Bibliothèque commune** liste les missions livrées avec Peyra, par dossier modèle, corrigé compris.

- **Donner** : elle s’adresse à une de vos distributions du même dossier modèle, comme une mission à vous.
- **Dupliquer** : la copie est à vous, avec son corrigé ; vous y changez ce que vous voulez. L’original ne se modifie pas.

Certaines commencent des mois après leur dossier modèle. Peyra prépare alors chaque dossier : il l’amène à la bonne date et y passe le travail des mois précédents. Comptez quelques secondes par dossier. L’onglet **Distributions** et **Suivre** disent où cela en est ; un étudiant ouvre son dossier dès qu’il est prêt. En cas d’échec, le dossier n’a pas changé : cliquez sur **Relancer la préparation**.

## La créer

1. Cliquez sur **Bibliothèque**, puis sur l’onglet **Missions**, puis sur **Nouvelle mission**.
2. Dans **Dossier modèle**, choisissez le modèle sur lequel elle se joue.
3. Donnez un **Titre** et cliquez sur **Créer la mission**.

La mission s’ouvre sur huit onglets : **Général**, **Tâches**, **Pièces**, **Corrigé**, **Référentiel**, **Réglages**, **Facture électronique** et **Distributions**. **Enregistrer** garde les changements de l’onglet.

## L’énoncé et les modules ouverts

Dans **Général**, l’**Énoncé** est ce que l’étudiant lit en ouvrant la mission : le contexte, ce qui est attendu. Sous **Modules ouverts**, cochez les parties du PGI que la mission utilise : **Pièces**, **Ventes**, **Achats et stocks**, **Comptabilité**, **Banque**, **Immobilisations et clôture**, **Fiscalité**, **Paie et social**, **Pilotage**. Le menu de l’étudiant ne montre que ces modules ; les autres lui répondent « Page introuvable ». Vous les voyez tous.

![L’onglet Général d’une mission](mission-general.png)

## Les tâches

Dans **Tâches**, chaque tâche a un **Intitulé**, une **Consigne** et un réglage **Cochée quand**, qui dit comment elle se coche :

- **Cochée par l’étudiant (« Tâche terminée »)** ;
- **Toutes les pièces arrivées sont comptabilisées ou écartées** ;
- **Le brouillard est vide : plus aucune écriture à valider** ;
- **Tous les relevés bancaires sont rapprochés** ;
- **DSN du mois déposée et acceptée, aucun rejet laissé sans nouveau dépôt** ;
- **Signalement déposé et accepté (arrêt de travail, reprise, fin de contrat), aucun rejet laissé sans nouveau dépôt**.

D’autres réglages suivent une requête SQL jointe ([P7](processus-p7.md)) et la [facture électronique](la-facture-electronique.md). Sauf la première, ces tâches se cochent seules, dès que le dossier est dans l’état voulu. **Monter** et **Descendre** changent l’ordre ; la ligne **Nouvelle tâche** en ajoute une.

![Les tâches d’une mission](mission-taches.png)

## Les pièces et le référentiel

L’onglet **Pièces** liste les pièces du dossier modèle, avec le nombre d’**Erreurs à repérer** glissées dans chacune. Dans **Référentiel**, cochez les activités du référentiel que la mission fait travailler (A1.2 · Contrôle des documents commerciaux, par exemple) : elles servent à positionner l’étudiant à la correction.

## Le niveau d’assistance

Dans **Réglages**, deux choix :

- **Niveau d’assistance** : **Guidé**, **Contrôles bloquants**, **Avertissements** ou **Aucun filet**. Ce sont les contrôles, les explications et les aides de saisie. Le niveau propre à un étudiant, réglé sur sa fiche, l’emporte sur celui de la mission. Pour choisir : [Le niveau d’assistance, écran par écran](niveau-d-assistance.md) ;
- **Comportement comptable des modules** : **Proposer** une écriture, **Laisser saisir** l’étudiant, ou **Comptabiliser** : l’écriture passe seule au brouillard.

![Les réglages d’une mission](mission-reglages.png)

## La donner à la classe

Dans **Distributions**, sous **Donner la mission**, choisissez la **Distribution**, la date **À rendre le**, puis cliquez sur **Donner la mission**. Les dossiers de la distribution reçoivent alors le niveau d’assistance, le comportement comptable et les modules de la mission. Si aucune distribution du modèle n’attend, l’onglet vous renvoie à **Distribuer le dossier modèle** : voir [Distribuer un dossier](distribuer.md).

![Les distributions d’une mission](mission-distributions.png)

## La date du dossier

La date de départ des dossiers se choisit à la distribution. Elle s’avance ensuite pendant la mission : voir [Suivre une mission en direct](suivre-une-mission.md). Avant de la donner, [produisez son corrigé](corrige-et-tolerances.md).

## Une mission type par processus

Pour chaque processus du référentiel, l’aide décrit une mission type, livrée avec Peyra ou à créer vous-même, avec ses tâches, ses modules et ce que la correction compare : [P1](processus-p1.md) (opérations commerciales), [P2](processus-p2.md) (inventaire et clôture), [P3](processus-p3.md) (TVA et impôts), [P4](processus-p4.md) (paie), [P5](processus-p5.md) (coûts et budgets), [P6](processus-p6.md) (analyse financière et investissement), [P7](processus-p7.md) (requêteur SQL et contrôles).

Les valeurs que les calculs lisent (taux, plafonds) sont décrites dans [Les paramètres réglementaires](parametres-reglementaires.md).
