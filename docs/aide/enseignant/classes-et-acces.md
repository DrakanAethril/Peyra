---
title: Les classes, qui entre dans Peyra et les administrateurs
summary: Créer et régler les classes de l’année, rattacher les enseignants, dire quel groupe de l’annuaire place les étudiants, autoriser un enseignant et désigner un administrateur.
section: administrer
order: 2
---

Cet article s’adresse aux **administrateurs**. Les écrans sont sous **Paramètres** : **Classes**, **Correspondance avec l’annuaire**, **Enseignants de la filière** et **Administrateurs**.

## Les classes de l’année

L’onglet **Classes** liste celles de l’année courante avec leur niveau, leur effectif, leurs enseignants et leur **Classe suivante**. Pour en créer une, remplissez **Nouvelle classe** : **Nom** (par exemple « BTS CG 1 »), **Année du BTS** (1re ou 2e), puis **Créer la classe**. La case **Classe de test** crée des étudiants fictifs pour essayer un dossier : elle ne se modifie plus dès que la classe a eu des étudiants.

![Les classes de l’année et leurs enseignants](administrer-classes.png)

Cliquez sur une classe pour la régler :

- **Classe suivante** : celle où passent ses étudiants l’année d’après ; **Aucune** pour une classe de fin de BTS ;
- **Enseignants de la classe** : tapez deux lettres du nom, choisissez, puis **Ajouter**. Un enseignant rattaché retrouve la classe dans **Mes classes** ;
- **Supprimer la classe** : impossible si elle a eu des étudiants, car leurs inscriptions sont leur historique.

![La fiche d’une classe : classe suivante et enseignants](administrer-classe-fiche.png)

## Qui entre dans Peyra

Peyra ne crée pas de comptes : il lit l’annuaire de l’établissement à chaque connexion.

- Un **étudiant** entre s’il appartient à un groupe de la filière. Dans **Correspondance avec l’annuaire**, vous dites quelle classe reçoit les nouveaux comptes de chaque groupe. Cette correspondance n’est lue qu’à la création du compte : un étudiant de deux groupes qui désignent deux classes, ou d’aucun, attend dans **À placer**.
- Un **enseignant** entre s’il appartient aux groupes de la filière, s’il figure sur la liste d’amorçage de l’installation, ou si vous l’ajoutez dans **Enseignants de la filière** : tapez son **Identifiant de l’annuaire** (vérifié à l’ajout), puis **Ajouter**. Peyra compte comme enseignants les enseignants de l’annuaire et aussi les personnels administratifs (rôles « personnel » et « responsable du personnel »).
- Tout autre compte est refusé.

![Les enseignants admis à entrer dans Peyra](administrer-enseignants.png)

## Les administrateurs

Dans **Administrateurs**, choisissez un enseignant dans **Désigner un administrateur**, puis **Désigner**. Un administrateur peut aussi être retiré, sauf s’il vient de la liste d’amorçage : celle-là se change dans la configuration du serveur.

![Les administrateurs de Peyra](administrer-administrateurs.png)

L’administrateur règle l’année, les classes, les accès et les valeurs réglementaires. Il n’a aucun passe-droit sur le dossier d’un étudiant. Tous ses gestes sont au **Journal d’administration** ; le **Journal des connexions** montre les connexions réussies et refusées.
