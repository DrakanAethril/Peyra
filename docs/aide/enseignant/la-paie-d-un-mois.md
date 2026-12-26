---
title: "La paie d’un mois, du bulletin à l’écriture"
summary: "Saisir les éléments du mois, calculer, valider, clore, passer l’écriture et les règlements. Et ce qui se reprend, dans quel ordre et par qui."
section: comptabilite-et-paie
order: 4
---

La paie se fait mois par mois, dans **Paie et social**. Le mois à payer est celui qui suit le dernier mois clos : tant qu’un mois n’est pas clos, le suivant attend.

## Établir un bulletin

1. Dans **Bulletins**, cliquez sur **Ouvrir le bulletin**, ou sur un matricule.
2. Dans **Éléments du mois**, saisissez les heures supplémentaires, les absences, les primes, les congés.
3. Cliquez sur **Calculer le bulletin** (F9). Sur une ligne, F5 montre le détail du calcul.
4. Lisez la carte **Contrôles**, puis cliquez sur **Valider le bulletin** et confirmez.

Ce que vous devez voir : le bulletin suivant « À faire » s’ouvre.

![Les bulletins d’un mois à payer](paie-bulletins.png)

## Que faut-il saisir à la main ?

- **Congés payés** : les heures, les jours pris, les jours acquis et le brut de la période de référence. Peyra ne tient pas de compteur. S’il manque une de ces cases, le bulletin n’est pas calculé.
- **Arrêt maladie** : dans **Absences**, donnez les deux dates et cliquez sur **Proposer le maintien**. Peyra propose les heures maintenues. L’étudiant saisit les heures d’**Absence maladie** et les indemnités journalières brutes des seuls jours maintenus.
- **Temps partiel** : Peyra ne connaît pas les jours travaillés. Il compte des journées égales du lundi au vendredi : pour une absence, corrigez les heures à la main.
- **Méthode de retenue pour absence** : **Horaire réel du mois** (choisi au départ) divise le salaire par les heures des jours ouvrés du mois. **Horaire mensuel moyen** le divise par l’horaire du contrat. Donnez la méthode dans la consigne : le montant change.

## Un contrôle empêche de valider

Cela n’arrive qu’en **Contrôles bloquants**. Lisez le défaut dans **Contrôles** :

- **« Une valeur saisie dans le bulletin diffère du calcul de l’outil »** : videz la case, le calcul revient.
- **Salaire sous le minimum** : corrigez la fiche du salarié. Voir [Les conventions collectives](conventions-collectives.md).

La ligne « Réduction générale calculée par l’outil » est une information, pas un défaut. En **Aucun filet**, il n’y a ni calcul ni contrôle : un bulletin faux se valide sans un mot.

## Clore le mois et passer l’écriture

1. Quand tous les bulletins sont validés, cliquez sur **Clore le mois**, dans **Bulletins**. Un étudiant peut le faire.
2. Dans **Écritures de paie**, cliquez sur **Passer l’écriture au brouillard**. Elle est datée du dernier jour du mois, sous la pièce PAIE-2026-04 pour avril.
3. Dans **Règlements**, passez les salaires nets, chaque organisme et le prélèvement à la source. Ils portent la date du dossier. Attendez la clôture : avant, les montants ne comptent que les bulletins déjà validés, et l’écran le rappelle.
4. Validez le tout dans **Comptabilité**, **Brouillard**.

![L’écriture de paie du mois et ses règlements](paie-ecritures.png)

**Le bouton n’apparaît pas ?** Le mois n’est pas clos, ou la date du dossier précède la fin du mois. En **Guidé** et en **Contrôles bloquants**, l’écriture attend cette date. Vous seul pouvez [avancer la date](points-de-restauration.md#changer-la-date-du-dossier).

Avec le comportement comptable **Laisser saisir**, l’étudiant saisit lui-même l’écriture. Avec **Comptabiliser**, elle part au brouillard à la clôture.

## Qu’est-ce qui se reprend, et par qui ?

- **Bulletin non validé** : l’étudiant corrige et recalcule.
- **Bulletin validé, mois ouvert** : **Annuler le bulletin**, l’étudiant aussi. Si l’écriture de paie était passée, Peyra la retire : supprimée au brouillard, contrepassée si elle était validée.
- **Fiche du salarié corrigée** : un bulletin validé garde l’emploi, le statut et la classification du jour de sa validation. Pour qu’il les reprenne, annulez-le et validez-le de nouveau.
- **Mois clos** : l’enseignant seul, avec **Rouvrir**, dans **Bulletins**. Le dernier mois clos seulement. Si des bulletins du mois suivant sont validés, annulez-les d’abord.
- **Règlements** : Peyra n’y touche pas. Si le net change, **Écritures de paie** signale que **le règlement passé ne correspond plus**, avec les deux montants : supprimez ou [contrepassez](saisir-valider-corriger.md) l’ancien règlement, puis repassez-le.

L’ordre : rouvrir le mois, annuler le bulletin, corriger, valider, clore, repasser l’écriture, puis les règlements. Pour plusieurs mois, un [point de restauration](points-de-restauration.md) est plus simple.

## La DSN et la provision pour congés

**Déclarations** montre la **DSN du mois**, avec ses contrôles, les **Signalements** et l’**Échéancier social**. L’étudiant dépose la DSN sur un portail simulé : rien n’est transmis à l’extérieur, et aucune écriture n’est passée. Sous un titre de colonne, un numéro comme S21.G00.30.001 est celui de la rubrique dans le vrai fichier. Voir [La DSN et les signalements](la-dsn-et-les-signalements.md).

**Éditions**, **Provision pour congés payés** calcule à la date du dossier les congés acquis depuis le 1er juin et leurs charges. Ceux de la période précédente, pas encore pris, n’y sont pas : ajoutez-les. Les charges y sont comptées après réduction générale. C’est pourquoi le corrigé de **Vasseur, exercice 2026** retient plus que l’écran : il ajoute les 7 jours restants de chacun, et compte les charges à 43 %, le taux de l’ouverture. L’écriture se saisit dans **Immobilisations et clôture**, **Travaux d’inventaire**, **Régularisations** : voir [P2](processus-p2.md).

## Un salarié en CDD

L’employeur verse 1 % pour la formation des CDD : rubrique **2655 Contribution CPF des CDD**. Les nouveaux dossiers l’ont. Dans un dossier plus ancien, un bandeau du **Plan de paie** (**Paramètres de paie**) propose **Ajouter les rubriques standard manquantes**. Faites-le dans votre modèle, avant de distribuer. Ajoutée dans une seule copie, elle change les charges, et la copie s’écarte du corrigé.

Sur un **CDD de deux mois au plus**, quand les impôts n’ont pas envoyé de taux, Peyra retire un abattement du net imposable avant de lire la grille du taux neutre : la moitié du SMIC net imposable, 766 € par mois depuis juin 2026. Il ne vaut que pour les deux premiers mois du contrat. Le net imposable du bulletin, lui, ne change pas.

Sur la fiche du salarié, remplissez **Terme initial** dans deux cas : le CDD a été prolongé, ou il n’a pas de terme précis (donnez alors la fin de sa période minimale). C’est cette date qui dit si le contrat est court, et le contrat de travail l’imprime. Sans date, Peyra prend la fin du contrat.

Voir aussi [P4, la mission type](processus-p4.md). Un mois de paie prêt à donner : « Octobre : heures supplémentaires et maladie », dans **Bibliothèque**, onglet **Missions**, **Bibliothèque commune**.
