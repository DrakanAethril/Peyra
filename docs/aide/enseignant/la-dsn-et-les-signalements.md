---
title: La DSN et les signalements
summary: "Déposer la DSN du mois sur le portail social simulé, lire un rejet ou un compte rendu, signaler un arrêt de travail ou une fin de contrat, obtenir l’attestation France Travail. Et ce qui diffère de la réalité."
section: comptabilite-et-paie
order: 6
---

La **DSN** (déclaration sociale nominative) est le fichier que l’employeur envoie chaque mois, à partir des bulletins. Elle dit à l’Urssaf, aux caisses de retraite, aux impôts, à l’assurance maladie et à France Travail qui a été payé, combien, et quelles cotisations sont dues. Certains événements n’attendent pas la fin du mois : ils se déclarent à part, par un **signalement**.

Peyra simule le portail où l’on dépose ces déclarations. **Rien n’est transmis à l’extérieur.**

## Déposer la DSN d’un mois

Tous les bulletins du mois doivent être validés.

1. Dans **Paie et social**, **Déclarations**, onglet **DSN du mois**, choisissez le mois.
2. Lisez les **Contrôles de cohérence** : ils comparent la déclaration aux bulletins.
3. Cliquez sur **Déposer la DSN**. Relisez ce qui part, cliquez de nouveau sur **Déposer la DSN**, puis sur **Déposer**.

Ce que vous devez voir : un accusé de réception, avec son numéro et la carte **À payer à l’échéance**.

**L’échéance** est le 15 du mois suivant, le 5 pour une entreprise de 50 salariés ou plus. Le jour qui compte est la date du dossier. Une DSN en retard est acceptée, et son compte rendu le dit. Plus de trois mois après l’échéance, elle est rejetée.

**Le dépôt ne passe aucune écriture.** Les cotisations se règlent dans **Écritures de paie** : voir [La paie d’un mois](la-paie-d-un-mois.md).

## Rejetée, ou acceptée avec une anomalie ?

- **Rejetée** : le dépôt ne compte pas. La page du rejet dit pourquoi : numéro de sécurité sociale absent ou en double, code APE (l’activité de l’entreprise) absent, prélèvement à la source qui ne suit pas le taux du salarié. Il faut corriger, puis déposer à nouveau.
- **Acceptée avec une anomalie** : le dépôt compte, mais la carte **Compte rendu métier** signale un défaut : une adresse incomplète, un retard, une absence maladie jamais signalée.
- **Acceptée sans anomalie** : les contrôles n’ont rien trouvé. Cela ne garantit pas que les montants sont justes.

![Un signalement accepté, avec une anomalie à corriger](dsn-compte-rendu.png)

## Corriger une DSN déjà déposée

Un dépôt ne change plus, même si vous corrigez ensuite un bulletin ou une fiche.

- **Jusqu’à la veille de l’échéance** : corrigez, puis cliquez sur **Annule et remplace**. La nouvelle DSN remplace l’ancienne en entier.
- **À partir de l’échéance** : la DSN acceptée ne se remplace plus. En entreprise, la correction passe dans la paie du mois suivant.

## Signaler un arrêt ou une fin de contrat

Onglet **Signalements** de **Déclarations**. Le délai est de cinq jours ouvrés, comptés à partir du lendemain :

- **Arrêt de travail** : à compter du jour où l’employeur reçoit l’avis d’arrêt. L’assurance maladie calcule les indemnités journalières avec ce signalement.
- **Reprise anticipée** : à compter du jour de la reprise, quand le salarié revient avant la date prévue. Le lien est sur la ligne de son arrêt. Une reprise à la date prévue ne se signale pas.
- **Fin de contrat** : à compter du dernier jour du contrat. Il faut d’abord enregistrer la sortie sur la fiche du salarié et valider son dernier bulletin.

Remplissez les dates, cliquez sur **Vérifier**, relisez, puis sur **Déposer le signalement**. Une erreur se corrige depuis l’accusé, par **Annule et remplace**, sans date limite dans Peyra.

![Le formulaire d’un arrêt de travail](dsn-arret.png)

**Le dernier jour travaillé** est le piège. Pour un arrêt, c’est la veille du premier jour d’arrêt, même un dimanche ou un jour férié. C’est le premier jour d’arrêt lui-même si le salarié a travaillé ce jour-là : cochez alors la case prévue.

**Signaler un arrêt ne remplit pas le bulletin.** L’absence s’y saisit à part. Si les dates diffèrent, le compte rendu de la DSN du mois le dit.

## Où est l’attestation France Travail ?

Le salarié qui part la donne à France Travail pour faire valoir ses droits au chômage. L’administration l’appelle aussi « document d’assurance chômage ». Elle ne sort que d’un signalement de fin de contrat accepté : bouton **Attestation (PDF)** sur l’accusé, ou lien sur la fiche du salarié, onglet **Fin de contrat**.

Elle donne les salaires mois par mois et les sommes versées à la rupture. Peyra n’a que les bulletins du dossier : les mois d’avant y sont écrits « Mois antérieurs au dossier, non repris ». Après un **Annule et remplace**, prenez la nouvelle attestation.

## Lire le fichier envoyé

Sur l’accusé, **Voir le fichier** montre la déclaration ligne par ligne : à gauche le numéro de la rubrique et sa valeur, à droite la même ligne en clair. **Télécharger le fichier** le donne en texte. En **Guidé** et en **Contrôles bloquants**, le bouton existe aussi avant le dépôt, sans téléchargement.

Seuls les versements à l’Urssaf et aux impôts y sont arrondis à l’euro, comme la norme le demande. Vos bulletins et vos écritures gardent les centimes.

**Ne déposez jamais ce fichier sur net-entreprises.fr.** C’est un essai, incomplet exprès : la carte **Ce que ce fichier ne contient pas** dit ce qui manque.

![Le fichier d’une déclaration, ligne par ligne et en clair](dsn-fichier.png)

## Ce que change le niveau d’assistance

- **Guidé** : les anomalies se lisent avant le dépôt, chacune avec sa règle. Un défaut grave empêche de déposer.
- **Contrôles bloquants** : même chose, sans la règle.
- **Avertissements** : rien n’est annoncé avant le dépôt. Un défaut grave donne un rejet, qui reste dans l’historique.
- **Aucun filet** : comme en **Avertissements**, sans le lien qui mène à la donnée à corriger.

À tous les niveaux, le contrôle **Numéro de sécurité sociale de chaque salarié** se lit avant le dépôt.

## Ce qui diffère de la réalité

- Le jour d’échéance compte en entier : en réalité, le dépôt ferme à midi. Une échéance qui tombe un samedi, un dimanche ou un jour férié n’est pas reportée.
- Les comptes rendus arrivent aussitôt, sur une seule page. En réalité, chaque organisme envoie le sien, parfois des jours après. Les codes d’anomalie (R01, A06) sont ceux de Peyra.
- Le retard est dit, la pénalité n’est pas calculée.
- Un nouveau salarié sans numéro de sécurité sociale peut en réalité être déclaré sous un numéro provisoire. Peyra rejette la DSN.
- Quand l’employeur maintient le salaire, l’arrêt peut en réalité attendre la DSN du mois. Peyra garde cinq jours pour tous.
- L’arrêt est toujours une maladie, et les indemnités journalières vont au salarié.
- Peyra veut une reprise après le dernier jour travaillé. En réalité, elle peut tomber ce jour-là.
- En réalité, un signalement envoyé en mode d’essai ne donne pas d’attestation. Celle de Peyra porte « Simulation pédagogique, sans valeur ».

## Cinq missions livrées

Elles sont dans **Bibliothèque**, onglet **Missions**, **Bibliothèque commune**, livrées avec leur corrigé :

- « Déposer la DSN d’août » (Menuiserie Vasseur, **Guidé**) : contrôler, déposer, lire l’accusé.
- « Fin de CDD : signalement et attestation » (Menuiserie Vasseur, **Contrôles bloquants**).
- « Signaler un arrêt de travail » (Expertise Trois Rivières, **Avertissements**) : le dernier jour travaillé suit un jour férié.
- « DSN de septembre : un rejet à traiter » (Alvéole Ingénierie, **Avertissements**) : un numéro de sécurité sociale manque. L’étudiant complète la fiche avant de déposer, ou après un rejet : les deux conviennent.
- « Saisonniers et arrêt maladie : la paie de septembre » (Auberge des Hautes-Fourmes, **Avertissements**) : la fin d’un contrat saisonnier et un arrêt de travail à signaler.

Ce que la correction en lit : [P4 · Gestion des relations sociales](processus-p4.md#ce-que-la-correction-compare). Les dépôts de toute une classe : onglet **Déclarations** de la classe, carte **Déclarations sociales**.
