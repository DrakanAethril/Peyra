---
title: Créer un dossier de société avec Claude
summary: Ajouter Peyra à votre claude.ai, laisser Claude inventer l’entreprise et ses opérations, relire puis publier le modèle.
section: premieres-ressources
order: 9
---

## Ce que fait Claude, ce que fait Peyra

Claude **invente les faits** : l’entreprise, ses clients et fournisseurs, ses salariés, ses opérations, ses missions. **Peyra calcule tout le reste** : totaux des pièces, TVA, bulletins de paie, amortissements, échéances d’emprunt, impôt sur les sociétés. Claude n’écrit donc jamais un montant que Peyra sait calculer, et Peyra refuse un document qui en contient un.

Vous utilisez **votre propre claude.ai** : c’est votre abonnement qui paie Claude, Peyra n’appelle aucun service d’intelligence artificielle. Rien n’est supprimé par ce chemin, et rien n’est publié sans vous.

Si le connecteur n’est pas ouvert à votre compte, l’écran **Avec Claude** vous le dit : demandez à un administrateur de l’ouvrir dans **Paramètres › Administration › Connecteur Claude**. En attendant, voyez la dernière partie de cet article.

## Ajouter Peyra à claude.ai

1. Cliquez sur **Bibliothèque**, **Nouveau dossier modèle**, puis sur **Avec Claude**.
2. **Choisissez d’abord le mot de passe du connecteur** (menu de votre compte, **Connexions à Claude**). Claude ne reçoit jamais votre mot de passe de l’établissement : il est propre au connecteur, il doit être solide, et il ne peut pas être celui de l’établissement. Le changer ou le retirer ferme toutes vos connexions.
3. Dans claude.ai, ajoutez un **connecteur personnalisé** avec l’adresse que l’écran affiche.
4. Claude vous renvoie vers Peyra : saisissez votre identifiant et le mot de passe du connecteur, puis autorisez. La connexion apparaît dans **Mes connexions**, où **Révoquer** la ferme à tout moment.

## Demander le dossier

Dans une conversation où le connecteur est activé, décrivez ce que vous voulez : le secteur, la forme juridique, l’effectif, le régime de TVA, la période, les processus visés, le nombre de missions. Claude vous propose d’abord l’histoire de l’entreprise : **relisez-la avant de le laisser continuer**, c’est là que se corrigent les choix de fond.

**Commencez par un trimestre.** Un trimestre est un dossier complet, bien plus simple à relire qu’une année, et il se prolonge ensuite.

## L’ordre des morceaux

Claude envoie le dossier **morceau par morceau**, toujours dans le même ordre :

1. **la société** (identité, plan de comptes, journaux, tiers, salariés) ;
2. **l’ouverture** (la balance d’ouverture) ;
3. **le scénario** (l’histoire des mois) ;
4. **les opérations d’un mois, puis la paie de ce mois**, mois après mois ;
5. **les missions**.

Chaque morceau est vérifié en entier avant la moindre écriture, puis installé. Un morceau long s’installe en quelques secondes à quinze secondes environ ; la paie d’un mois en prend six à onze. Pendant une installation, un nouvel envoi est mis en attente : Claude le renvoie lui-même quelques secondes plus tard.

## Que faire d’un refus

Un refus est **normal** : il arrive deux ou trois fois dans une construction. Peyra refuse le morceau entier, sans rien écrire, et dit où est le premier défaut et comment le corriger (un compte absent du plan, un code trop long, un montant que Peyra calcule…). Claude corrige ce seul point et renvoie le morceau : vous n’avez rien à faire. La page de la construction garde la trace de ces refus dans **Refus notés**.

Si Claude s’obstine ou se trompe d’endroit, dites-le-lui en une phrase. Dites-lui aussi, s’il n’a pas compris, de relire le guide du format avant de réessayer.

## Suivre la construction

Le modèle apparaît dans **Bibliothèque** avec son état : **En construction**, **Contrôle en cours**, **À corriger** ou **À relire**. Sa page, que Claude vous donne à la fin, montre :

- les **morceaux** reçus, et **Revenir avant ce morceau** pour défaire ce qui suit ;
- **Ce que Peyra a calculé**, mois par mois : chiffre d’affaires, achats, TVA, paie, trésorerie, résultat provisoire ;
- le **rapport de vraisemblance**, qui signale sans rien refuser (une trésorerie élevée, un taux de marque inhabituel) : lisez-le comme une liste de points à regarder, pas comme une erreur ;
- les **noms à relire**, pour vous assurer qu’aucun ne ressemble à une vraie personne.

La page se met à jour seule ; vous pouvez la quitter pendant une installation.

## Reprendre dans une conversation nouvelle

Une conversation n’a pas besoin d’être la même du début à la fin. Dans une conversation nouvelle, avec le connecteur activé, dites : « reprends la construction en cours de mon dossier ». Claude lit l’état de la construction dans Peyra (morceaux reçus, tiers, salariés, ce que Peyra a calculé) et écrit la suite. Il n’a pas besoin des morceaux déjà envoyés.

## Terminer, relire, publier

1. Quand tout est envoyé, **Terminer et contrôler** (Claude peut le faire aussi) : Peyra joue la clôture dans une copie, sans rien écrire dans le dossier. Le résultat arrive dans la minute.
2. **À corriger** : le contrôle a trouvé un écart, et la page le décrit. Un défaut dans une mission se corrige en le demandant à Claude ; un autre se corrige dans le dossier (**Ouvrir le dossier**), puis **Relancer le contrôle**.
3. **À relire** : le contrôle est vert. **Ouvrez le dossier, lisez ses pièces et ses corrigés** : un contrôle automatique ne remplace pas votre œil.
4. **Publier** demande deux attestations : vous avez relu le dossier, ses pièces et ses corrigés ; il ne contient aucune donnée réelle. Si Peyra n’a pas pu imprimer une pièce, la page la nomme et propose **Réessayer l’impression** ; publier sans elle demande une attestation de plus, car elle ne s’imprimera plus ensuite. Le modèle devient alors un modèle ordinaire : il se distribue, se partage et se duplique. **Abandonner la construction** (en tapant son titre) supprime le brouillon.

Un modèle publié **se prolonge** : demandez à Claude de le prolonger de quelques mois, il part d’une copie.

## Ce que cela coûte

Pour un trimestre, la recette a mesuré environ **190 appels** à Peyra, soit de l’ordre de **240 000 jetons** lus et écrits par Claude, pour dix morceaux envoyés en six minutes environ, dont **trois refus** corrigés sans aide. Les 21 outils de Peyra et le guide du format pèsent à eux seuls plusieurs dizaines de milliers de jetons au début de la conversation. Une année entière demande plusieurs fois cela : comptez trois à quatre fois, ce qui est une estimation, pas une mesure. Selon votre abonnement, cela peut remplir plusieurs fenêtres d’usage : construisez par trimestres.

Peyra pose aussi ses propres limites, par enseignant : **trois constructions** en cours à la fois, **soixante envois par heure**, **cent vingt vérifications par heure**. Dépassées, Claude reçoit le délai à attendre.

## Sans connecteur

Le connecteur n’est qu’un des départs de **Nouveau dossier modèle**. Sans lui, vous pouvez toujours [partir d’un dossier vide, d’une copie ou d’un FEC](premier-dossier-modele.md), puis [fabriquer des pièces](pieces-et-erreurs.md) et [créer une mission](premiere-mission.md).

Pour la suite, une fois le modèle publié : [Suivre et faire travailler ses classes avec Claude](suivre-ses-classes-avec-claude.md).
