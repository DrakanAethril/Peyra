---
title: P4 · Gestion des relations sociales
summary: "Les missions types de la paie du mois, d’une embauche et d’une fin de contrat, et ce que la correction compare."
section: les-sept-processus
order: 4
---

## Ce que couvre ce processus

P4 comprend A4.1 (veille sociale), A4.2 (formalités et information des salariés), A4.3 (gestion comptable de la paie) et A4.4 (performance du processus). Il se joue dans le module **Paie et social** : **Salariés**, **Bulletins**, **Éditions**, **Déclarations**, **Écritures de paie** et **Paramètres de paie**. La **DSN**, la déclaration mensuelle des salaires, se dépose sur un portail simulé : rien n’est transmis à l’extérieur.

## La mission type : « La paie du mois »

Cinq missions sur la paie d’un mois sont livrées avec Peyra, corrigé compris (**Bibliothèque**, onglet **Missions**, **Bibliothèque commune**) : « Octobre : heures supplémentaires et maladie » (Menuiserie Vasseur), « Paie d’avril : saison fiscale et arrêt maladie » (Expertise Trois Rivières), « Paie d’août : congés, prime de vacances et forfaits » (Alvéole Ingénierie), « Paie de juillet : 39 heures, repas et 14 juillet » et « Saisonniers et arrêt maladie : la paie de septembre » (Auberge des Hautes-Fourmes). Données à une classe, elles préparent elles-mêmes les mois précédents dans chaque dossier. Distribuez donc le dossier modèle une fois par mission de paie : sur des dossiers où ces mois sont déjà clos, la préparation de la seconde échoue.

Pour la vôtre, voici un modèle à créer sur **Vasseur, à-nouveaux 2026**, daté du 31 mars 2026 : la paie d’avril. Elle vise A4.3.

- **Pièces** : aucune. Les onze salariés, leurs conditions de contrat et leurs bulletins précédents sont dans le dossier.
- **Consigne** : les éléments du mois, salarié par salarié (heures supplémentaires, absences, congés avec leurs jours et leur brut de référence).
- **Tâches** : **Établir les bulletins du mois** et **Comptabiliser la paie** (réglage **Cochée par l’étudiant**), puis **Valider le brouillard** (cochée d’elle-même quand plus aucune écriture n’attend).
- **Modules ouverts** : **Paie et social** et **Comptabilité**. Sans **Comptabilité**, l’étudiant ne peut pas valider le brouillard.
- **Date** : avancez les dossiers au 30 avril avant l’écriture de paie, l’étudiant ne peut pas le faire.
- **Comportement comptable** : **Proposer**.
- **Niveau d’assistance** : il change tout ici (voir aussi [les autres écrans](niveau-d-assistance.md)).
  - **Guidé** et **Avertissements** : l’étudiant saisit les éléments du mois, Peyra calcule. Un défaut est signalé, il n’empêche pas de valider.
  - **Contrôles bloquants** : même calcul, mais un défaut empêche de valider le bulletin.
  - **Aucun filet** : le bulletin part vide, l’étudiant ajoute chaque rubrique (Inser). Rien ne lui signale une erreur.

![Un bulletin à établir : les éléments du mois](p4-bulletin.png)

Le déroulé complet, du bulletin aux règlements, et ce qui se reprend : [La paie d’un mois](la-paie-d-un-mois.md). Ce que change la convention de la société : [Les conventions collectives](conventions-collectives.md).

## Une embauche

Trois missions livrées contiennent une embauche : « Embauche et premier bulletin » (Menuiserie Vasseur), « Embauche d’une ingénieure débutante » (Alvéole Ingénierie) et « Départ à la retraite et embauche » (Expertise Trois Rivières). Elles visent A4.2. Dans la vôtre, ouvrez le module **Paie et social**. L’étudiant suit ce chemin :

1. **Salariés**, **Nouveau salarié** : l’état civil, le contrat, le **Niveau de la convention**, le salaire. La **Période d’essai** rappelle sous la case ce que permet la convention.
2. Onglet **Formalités** de la fiche : **Déclarer sur le portail social**, puis **Déposer la DPAE**. Le portail est simulé, et refuse un dépôt incomplet en donnant le motif (« Lieu de naissance du salarié absent »).
3. Au même endroit : **Générer le contrat (PDF)**, la date de la visite d’information et de prévention, les affiliations aux organismes.
4. **Registre unique du personnel** : le salarié y figure.

Un changement de salaire ou d’emploi se saisit sur la fiche, avec une nouvelle date dans **À compter du** : les conditions précédentes restent dans l’**Historique**.

## Une fin de contrat

Trois missions livrées la font travailler : « Démission d’un cadre » (Alvéole Ingénierie), « Départ à la retraite et embauche » (Expertise Trois Rivières) et « Saisonniers et arrêt maladie : la paie de septembre » (Auberge des Hautes-Fourmes, fin d’un contrat saisonnier).

Dans la fiche d’un salarié, l’onglet **Fin de contrat** enregistre une sortie : le **Motif** (**Démission**, **Licenciement pour motif personnel** ou **économique**, **Rupture conventionnelle**, **Départ volontaire à la retraite**, **Mise à la retraite**, **Rupture pendant la période d’essai**), la date de notification, le **Dernier jour du contrat**, une **Qualification** (**Faute grave**, **Faute lourde**) et, si l’employeur dispense, **Préavis non effectué, payé à compter du**. Une fois la sortie enregistrée, Peyra propose le préavis, celui de la convention ou de la loi s’il est plus long. Il calcule les indemnités sur le dernier bulletin, où l’étudiant saisit les congés restants et le salaire de référence. Il produit le certificat de travail, puis le reçu pour solde de tout compte quand ce bulletin est validé. L’**attestation France Travail** vient en dernier : l’étudiant l’obtient en signalant la fin de contrat sur le portail social simulé.

![La sortie d’un salarié](p4-fin-de-contrat.png)

Un CDD rompu avant son terme et le maintien de salaire en maladie aux deux tiers (rubrique 1225) sont aussi couverts. Un dossier modèle installé avant ces cas n’a pas les rubriques qu’ils demandent : un bandeau du **Plan de paie** propose **Ajouter les rubriques standard manquantes**, sans rien toucher de l’existant.

## La DSN et les signalements

Cinq missions livrées les font travailler : « Déposer la DSN d’août » et « Fin de CDD : signalement et attestation » (Menuiserie Vasseur), « Signaler un arrêt de travail » (Expertise Trois Rivières), « DSN de septembre : un rejet à traiter » (Alvéole Ingénierie) et « Saisonniers et arrêt maladie : la paie de septembre » (Auberge des Hautes-Fourmes). Elles visent A4.2 (formalités) et A4.3 (gestion comptable de la paie), et A4.1 pour l’arrêt de travail. Les règles, les délais et ce qui diffère de la réalité : [La DSN et les signalements](la-dsn-et-les-signalements.md).

## Ce que la correction compare

- **Les écritures** : la paie du mois (salaires, charges, net à payer, prélèvement à la source) et ses règlements. Un élément oublié dans un bulletin se voit là.
- **La paie**, pour les salariés que votre corrigé a embauchés, modifiés ou fait sortir : le niveau de convention, la modalité, la période d’essai, le préavis (la date de notification et le dernier jour) et l’indemnité de rupture du bulletin validé.
- **Les déclarations sociales**, si votre corrigé en a déposé : la DSN du mois et chaque signalement, faits ou non, dans les délais ou non, et les dates saisies. Un rejet est compté à part, sans rien retirer. Les montants de la DSN ne sont pas comparés : les écritures de paie le font déjà.

Les lignes du bulletin ne sont pas comparées une à une : cliquez sur **Ouvrir son dossier** depuis la copie, et lisez-le avec le détail du calcul. Pour le reste : [Corriger par comparaison](correction-par-comparaison.md).

Pour articuler la paie de Peyra avec une séance sur un logiciel de paie : voir [Une séance sur Silae](seance-silae.md).
