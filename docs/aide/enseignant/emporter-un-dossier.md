---
title: Emporter un dossier
summary: Télécharger tout un dossier dans une archive qui se consulte sans connexion, dans un navigateur.
section: conduire-la-classe
order: 15
---

## À quoi sert l’archive

L’archive est un fichier `.zip` qui rassemble un dossier tel qu’il est au moment où vous la demandez. Elle s’ouvre dans un navigateur, sans connexion et sans compte Peyra : pour montrer un dossier dans une salle sans réseau, ou garder une trace d’un travail.

Vos étudiants ont le même onglet dans leurs dossiers. Chacun prépare et télécharge sa propre archive : vous ne voyez pas les leurs, et ils ne voient pas la vôtre.

## Préparer et télécharger

1. Ouvrez le dossier, puis **Système d’information** et l’onglet **Emporter le dossier**.
2. Cliquez sur **Préparer l’archive**. La préparation prend de quelques secondes à quelques minutes ; quand toute la classe demande la sienne, elles passent l’une après l’autre. Vous pouvez quitter la page.
3. Revenez sur l’onglet et cliquez sur **Télécharger**.

L’archive ne suit pas le dossier. Après de nouvelles écritures, cliquez sur **Préparer une nouvelle archive** : elle remplace la précédente.

## L’ouvrir : la décompresser d’abord

1. Décompressez toute l’archive. Sous Windows : clic droit sur le fichier, puis **Extraire tout**. Sous Mac : double clic.
2. Dans le dossier obtenu, ouvrez **index.html** par un double clic.

Si la page demande de décompresser l’archive, c’est qu’elle a été ouverte depuis le fichier `.zip`. Elle fonctionne dans Chrome, Edge et Firefox. Rien de ce qui y est tapé ne quitte l’ordinateur.

## Ce qu’elle contient

- la page de consultation : balance, grand livre, journaux, tiers et échéances, pièces, recherche, et un requêteur SQL ;
- les états en PDF et en tableur, le FEC, les bulletins de paie, les factures émises et les pièces reçues ;
- les déclarations sociales acceptées, s’il y en a : l’accusé, le fichier et l’attestation France Travail, dans le dossier `paie/DSN/` ;
- les tickets Z de la caisse et l’e-reporting accepté par la plateforme, s’il y en a : deux tableurs du dossier `etats/` ;
- la base de données du dossier, les requêtes enregistrées et la piste d’audit.

Le fichier `LISEZ-MOI.txt` donne la date du dossier et l’heure à laquelle les données ont été lues. Si un PDF n’a pas pu être produit, il y est nommé : préparez une nouvelle archive pour l’obtenir.

## Ce qui n’y est pas

- les modules que la mission n’ouvre pas : l’archive d’un étudiant ne contient que ce que son dossier lui montre ;
- le corrigé de la mission, les erreurs que vous avez glissées dans les pièces, vos gestes de préparation ;
- les pièces qui ne sont pas encore arrivées à la date du dossier, même dans l’archive d’un dossier modèle.

L’archive se consulte, elle ne se modifie pas et ne se réimporte pas dans Peyra. Pour garder un état auquel revenir, posez un [point de restauration](points-de-restauration.md).

Pendant une épreuve, un étudiant ne peut ni préparer ni télécharger d’archive, d’aucun de ses dossiers.
