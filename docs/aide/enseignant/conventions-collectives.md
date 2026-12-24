---
title: "Les conventions collectives"
summary: "Choisir la convention d’un dossier, ce qu’elle change dans un bulletin, ce que Peyra contrôle, et ses limites pour les cinq conventions livrées."
section: comptabilite-et-paie
order: 5
---

Peyra livre cinq conventions, celles des cinq [sociétés d’exemple](dossier-de-demonstration.md) :

- **3222**, menuiseries, charpentes et constructions industrialisées : Menuiserie Vasseur ;
- **787**, cabinets d’experts-comptables : Expertise Trois Rivières ;
- **1486**, bureaux d’études (Syntec) : Alvéole Ingénierie ;
- **1979**, hôtels, cafés, restaurants : Auberge des Hautes-Fourmes ;
- **2216**, commerce à prédominance alimentaire : Le Panier des Sucs.

Sans convention, la paie suit le seul Code du travail.

## Lire la convention d’un dossier

Dans **Paie et social**, **Paramètres de paie**, onglet **Convention collective** : salaires minima, primes, maladie, préavis, indemnités, chacun avec sa source et sa date de lecture. Un texte marqué « à vérifier » n’a pas pu être confirmé.

![La fiche d’une convention collective](convention-fiche.png)

## Choisir ou changer de convention

1. **Paramètres de paie**, onglet **Établissement**, liste **Convention collective**, puis **Enregistrer** (F10).
2. Onglet **Plan de paie** : si un bandeau le propose, cliquez sur **Ajouter les rubriques de la convention**.
3. **Salariés** : un bandeau nomme les salariés à reclasser. Ouvrez chaque fiche et choisissez le **Niveau de la convention**.

Ne sautez pas l’étape 3 : un niveau de l’ancienne convention ne compte plus, et le salaire minimum n’est plus contrôlé. Peyra ne reclasse personne à votre place, mais il le dit, à vous comme à l’étudiant :

- à l’enregistrement de la nouvelle convention, combien de salariés sont à reclasser ;
- dans **Établissement** et dans **Salariés**, leurs noms, tant qu’il en reste ;
- dans la fiche, **Salarié à reclasser** ;
- dans la carte **Contrôles** du bulletin, **minimum non contrôlé**. Ce n’est pas un défaut : le bulletin se valide.

La **Classification** imprimée suit le nouveau niveau, sauf si quelqu’un l’a tapée à la main : Peyra la garde et demande de la vérifier.

**Les bulletins déjà validés ne changent pas.** Les autres se calculent avec la nouvelle convention. Un étudiant qui a la paie ouverte peut changer ce réglage : pour toute une classe, faites-le dans votre modèle, avant de [distribuer](distribuer.md).

## Ce qu’elle change dans un bulletin

- **Prime d’ancienneté**, à partir de 3 ans, ajoutée toute seule : 3222 (selon le niveau) et 787 (la même à tous les niveaux).
- **Prime de vacances**, avec les congés payés : 20 % de l’indemnité de congés en 3222, 10 % en 1486.
- **Heures supplémentaires** : en 787, 10 % de la 36e à la 39e heure de chaque semaine, puis 25 % et 50 %. Tapez les heures de chaque semaine dans **Heures au-delà de la 35e** (« 4 6 2 ») : Peyra les répartit.
- **39 heures par semaine** : en 1979, les heures de la 36e à la 39e sont payées chaque mois, majorées de 10 %, sans rien saisir. L’étudiant saisit les suivantes, dans **Heures au-delà de la 39e** : 20 % jusqu’à la 43e, puis 50 %.
- **Repas et jours fériés** : en 1979, **Éléments du mois** propose le nombre de repas et demande, pour chaque jour férié, s’il est chômé, travaillé ou compensé.
- **Maladie** : après un an d’ancienneté, chaque convention a son maintien. Peyra retient le plus favorable, jour par jour, entre elle et la loi. En 787 et en 2216, le salaire net est maintenu : Peyra cherche le brut qui le donne. En 2216, la carte demande la **nature** de l’arrêt : une hospitalisation ou un accident du travail supprime les sept jours de carence.
- **Pause payée**, en 2216 : 5 % des heures en plus du salaire de base, sur la ligne 1050.
- **Prime annuelle**, en 2216 : un mois de salaire en décembre après un an d’ancienneté, sur la ligne 1030. Au-delà de dix jours d’absence, ou pour un départ à la retraite ou un licenciement économique, Peyra propose la part de l’année.
- **Prévoyance de branche** : en 1486 et en 2216, sur deux lignes, 2052 et 2054 ; en 1979, sur la seule ligne 2052, pour tout le personnel, cadres compris.
- **Forfait jours** : en 1486, avec la **Modalité 3** ; en 2216, avec le nombre de jours écrit au contrat d’un cadre. Peyra refuse alors les heures supplémentaires.

La mission livrée « Paie d’août : congés, prime de vacances et forfaits » (Alvéole Ingénierie) fait travailler ces règles de la 1486. Pour la 1979, « Paie de juillet : 39 heures, repas et 14 juillet » (Auberge des Hautes-Fourmes) fait travailler les heures au-delà de 35 heures, les repas et le jour férié travaillé. Pour la 2216, « Paie de décembre : prime annuelle, pause payée et heures des fêtes » et « Arrêt maladie et passage du niveau A au niveau B » (Le Panier des Sucs).

## Ce que Peyra contrôle

La carte **Contrôles** du bulletin compare le salaire de base au minimum du niveau, ou au SMIC s’il est plus haut. En 1486, elle vérifie aussi la modalité ; en 1486 et en 1979, que l’employeur paie au moins la moitié de la prévoyance et de la santé.

![Les contrôles d’un bulletin en convention 1486](convention-bulletin.png)

Un défaut ne bloque la validation qu’en **Contrôles bloquants**. Dans la fiche d’un salarié en CDI, une période d’essai trop longue est refusée en **Guidé** et en **Contrôles bloquants**, signalée en **Avertissements**. En CDD, Peyra ne la contrôle pas : la loi (article L1242-10 du Code du travail) la compte en jours par semaine de contrat, avec un plafond. La case de la fiche le rappelle. À la sortie d’un salarié, Peyra propose le préavis et calcule l’indemnité, au plus favorable de la loi et de la convention.

Un dernier jour avant la fin du préavis s’enregistre toujours, car un salarié peut en être dispensé. L’onglet **Fin de contrat** affiche alors **Préavis trop court** : en rouge en **Guidé** et en **Contrôles bloquants**, en orange en **Avertissements**, rien en **Aucun filet**. En 1486, une mise à la retraite à 70 ans demande quatre mois.

**Apprenti** : quand une nouvelle année de contrat commence en cours de mois, la carte dit ce qui manque à partir de ce jour. Le mois suivant, c’est un défaut.

## Les limites à connaître avant de corriger

- **Congés payés au départ** : Peyra ajoute le salaire du dernier mois au brut de référence, même si ce mois tombe après la période. C’est favorable au salarié ; un calcul à la main peut donner un peu moins. Dans **Congés : brut de la période de référence avant ce mois**, n’ajoutez pas le dernier mois vous-même.
- **Temps partiel** : les jours travaillés ne sont pas connus. Peyra compte des journées égales du lundi au vendredi.
- **787** : la convention remplace les heures supplémentaires par du repos, sauf accord écrit. Peyra les paie et ne compte pas le repos.
- **1486** : les cotisations de santé de 2026 viennent du contrat de l’entreprise d’exemple, 74 € partagés par moitié, et non de la branche. Un an d’ancienneté est demandé pour tout arrêt, même un accident du travail. Passé dix ans, l’indemnité de licenciement d’un non-cadre compte un tiers de mois pour toutes les années : c’est la lecture la plus favorable du texte.
- **1979** : Peyra compte les repas dans le taux des heures supplémentaires, comme l’Urssaf. Le point est discuté : un tribunal a jugé le contraire le 16 décembre 2025, en première instance (Dijon, RG 25/00259). Les six jours fériés garantis restent six l’année où le droit s’ouvre, celle d’un départ et pour un temps partiel sur moins de cinq jours : le texte réduit ce dernier cas, à vous de le corriger. Un préavis en jours compte le jour de la notification.
- **2216** : un accident de trajet se saisit en maladie. Quand un arrêt dépasse deux mois, la carence tombe, mais un bulletin déjà validé ne se corrige pas seul : la carte dit les jours à régulariser. Pour un licenciement économique dès 50 ans, Peyra ajoute la majoration de 20 % et demande de vérifier les cas où elle n’est pas due.

Un écart avec votre corrigé papier ? F5, sur la ligne du bulletin, montre le calcul. Voir [La paie d’un mois](la-paie-d-un-mois.md) et [P4](processus-p4.md).
