---
title: "Les paramètres réglementaires : millésimes, valeurs et sources"
summary: Lire les taux, plafonds et barèmes que Peyra applique, vérifier leur source, et, pour un administrateur, inscrire une nouvelle valeur datée.
section: administrer
order: 3
---

Les calculs de Peyra (paie, TVA, impôt sur les sociétés, liasse) ne portent aucun taux écrit en dur. Ils lisent les **paramètres réglementaires**, datés, à la **date du dossier** de l’étudiant. Tous les enseignants peuvent les consulter ; seuls les administrateurs les modifient.

## Lire les valeurs d’une année

Ouvrez **Paramètres** : l’onglet **Paramètres réglementaires** s’ouvre sur le **Millésime** de l’année en cours. Un millésime liste chaque valeur qui s’applique au moins un jour de cette année : les SMIC de janvier, de juin et de décembre 2026 font trois lignes.

![Les valeurs réglementaires du millésime 2026](reglementaire-liste.png)

- Les filtres **Social** et **Fiscal** (à côté de **Tous les domaines**) filtrent par domaine ; la zone **Clé ou libellé** cherche un paramètre.
- Chaque ligne donne la **Valeur**, la date depuis laquelle elle **S’applique**, sa **Source** (un lien vers la page officielle, avec le jour où elle a été lue) et son **État**.
- **Vérifiée** veut dire que la valeur a été relue sur la page officielle. **À vérifier** veut dire qu’elle est la meilleure valeur connue, pas encore contrôlée : relisez-la sur la source avant de vous en servir en classe.

## Une valeur et son historique

Cliquez sur un paramètre : la fiche montre la valeur **En vigueur aujourd’hui** et, dessous, les **Valeurs datées**, la plus récente d’abord, chacune avec sa source et la date de son installation. Quand un calcul a besoin de ce paramètre, il prend la ligne qui s’applique à la date du dossier : un dossier de mars 2026 lit le SMIC de mars, pas celui de juin.

Menuiserie Vasseur, Expertise Trois Rivières et Alvéole Ingénierie, et toutes leurs copies, gardent pour décembre 2026 les valeurs relevées le 30 novembre : leur paie se calcule encore au SMIC de 12,31 €, celui de leurs missions et de leurs corrigés. Un dossier nouveau lit le SMIC de décembre, 12,51 €. À partir de janvier 2027, tous les dossiers lisent les mêmes valeurs. Une valeur saisie par un administrateur, elle, s’applique à tous les dossiers.

![La fiche d’un paramètre : valeur en vigueur et valeurs datées](reglementaire-valeur.png)

## Inscrire une nouvelle valeur (administrateurs)

Le SMIC, les plafonds de la sécurité sociale ou un taux changent souvent au 1er janvier, parfois en cours d’année.

1. Sur la fiche du paramètre, cliquez sur **Nouvelle valeur datée**.
2. Renseignez la **Date d’effet** (le premier jour où la valeur s’applique) et la **Valeur**.
3. Dans **Source**, collez l’adresse de la **Page officielle** lue et la date de **Consultée le**. Cochez **Valeur vérifiée** seulement si vous l’avez lue sur cette page.
4. Ajoutez une **Note** si utile (ce qui a changé, une réserve), puis cliquez sur **Enregistrer la valeur** (F10).

![Le formulaire d’une nouvelle valeur datée](reglementaire-nouvelle.png)

Deux règles à connaître :

- on ne crée qu’une valeur datée pour un paramètre **existant**, et sa forme ne change pas (même nombre de tranches, mêmes champs) ;
- une date d’effet déjà inscrite **corrige** la valeur de ce jour : l’ancienne reste dans l’historique, et les calculs lisent la nouvelle.

Une valeur que vous avez saisie n’est jamais écrasée par une mise à jour de Peyra. Un paramètre nouveau, ou un millésime entier, arrive avec une version de Peyra : c’est l’affaire de la personne qui l’installe, pas un écran.

Pour savoir quels barèmes servent à quelle mission, lisez [Les sept processus](processus-p4.md), en particulier la paie. Les salaires minima et les primes d’une branche viennent, eux, de sa [convention collective](conventions-collectives.md).
