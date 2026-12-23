---
title: P4 · Gestion des relations sociales
summary: "La mission type de la paie du mois et des fins de contrat : bulletins, écritures de paie, ruptures, préavis, maintien de salaire."
section: les-sept-processus
order: 4
---

## Ce que couvre ce processus

P4 comprend A4.1 (veille sociale), A4.2 (formalités et information des salariés), A4.3 (gestion comptable de la paie) et A4.4 (performance du processus). Il se joue dans le module **Paie et social** : **Salariés**, **Bulletins**, **Éditions**, **Déclarations**, **Écritures de paie** et **Paramètres de paie**. La **DSN** est un état préparatoire en lecture seule : rien n’est déposé.

Peyra ne livre pas encore de mission de démonstration pour P4. Voici comment la monter ; les écrans décrits sont ceux du dossier modèle.

## La mission type : « La paie du mois »

- **Pièces** : aucune. Les salariés, leurs conditions de contrat et leurs bulletins précédents sont dans le dossier modèle (**Vasseur, à-nouveaux 2026** compte onze salariés, dont un apprenti).
- **Tâches** : **Établir les bulletins du mois** et **Comptabiliser la paie** (réglage **Cochée par l’étudiant**), puis **Valider le brouillard** (cochée d’elle-même quand plus aucune écriture n’attend).
- **Modules ouverts** : **Paie et social** et **Comptabilité**.
- **Niveau d’assistance** : il change tout ici (voir aussi [les autres écrans](niveau-d-assistance.md)).
  - **Guidé** : le bulletin se calcule, l’étudiant le contrôle.
  - **Contrôles bloquants** et **Avertissements** : l’étudiant saisit les éléments du mois (heures supplémentaires, absences, primes…), Peyra calcule ; une anomalie bloque la validation, ou seulement s’affiche.
  - **Aucun filet** : le bulletin part vide et l’étudiant ajoute chaque rubrique (Inser).
- **Comportement comptable** : **Proposer**. La paie propose l’écriture du mois ; elle se lit dans **Écritures de paie**, avec le règlement des salaires et des organismes.

![Un bulletin à établir : les éléments du mois](p4-bulletin.png)

Dans **Bulletins**, le mois se clôt quand tous les bulletins sont validés. L’étudiant ouvre un bulletin, remplit **Éléments du mois**, clique sur **Calculer le bulletin** (F9) ; F5 donne le détail du calcul de chaque ligne.

Sous les jours d’absence sans versement, la liste **Méthode de retenue pour absence** fixe le taux horaire des absences, des congés payés pris et des arrêts maladie, et celui du salaire maintenu pour eux :
- **Horaire réel du mois**, choisi par défaut : le salaire divisé par les heures des jours ouvrés du mois (du lundi au vendredi, hors jours fériés chômés). La retenue suit le nombre de jours du mois.
- **Horaire mensuel moyen** : le salaire divisé par l’horaire du contrat (151,67 h pour 35 h par semaine). Le taux est le même chaque mois.

Chaque bulletin garde sa méthode et l’imprime en filigrane en bas de page. Les bulletins établis avant l’arrivée de cette liste restent calculés sur l’horaire mensuel moyen.

## Les cas de paie

Dans la fiche d’un salarié, l’onglet **Fin de contrat** enregistre une sortie : le **Motif** (**Démission**, **Licenciement pour motif personnel** ou **économique**, **Rupture conventionnelle**, **Départ volontaire à la retraite**, **Mise à la retraite**, **Rupture pendant la période d’essai**), la date de notification, le **Dernier jour du contrat**, une **Qualification** (**Faute grave**, **Faute lourde**) et, si l’employeur dispense, **Préavis non effectué, payé à compter du**. Peyra propose le préavis légal, puis calcule les indemnités sur le dernier bulletin ; elle produit ensuite le certificat de travail et le reçu pour solde de tout compte.

![La sortie d’un salarié](p4-fin-de-contrat.png)

Un CDD rompu avant son terme et le maintien de salaire en maladie aux deux tiers (rubrique 1225) sont aussi couverts. Un dossier modèle installé avant ces cas n’a pas les rubriques qu’ils demandent : un bandeau de **Paramètres de paie** propose **Ajouter les rubriques standard manquantes**, sans rien toucher de l’existant.

## Ce que la correction compare

Les **écritures**, ici celles de la paie : salaires, charges, net à payer, prélèvement à la source, règlements. Le bulletin lui-même n’est pas comparé : ouvrez le dossier de l’étudiant depuis la copie (**Ouvrir son dossier**) et lisez-le, avec le détail du calcul. Pour le reste : [Corriger par comparaison](correction-par-comparaison.md).

Pour articuler la paie de Peyra avec une séance sur un logiciel de paie : voir [Une séance sur Silae](seance-silae.md).
