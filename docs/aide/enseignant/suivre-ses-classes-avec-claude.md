---
title: Suivre et faire travailler ses classes avec Claude
summary: Demander à Claude où en sont vos classes, distribuer un modèle publié, créer une mission, relire son corrigé et la donner.
section: conduire-la-classe
order: 14
---

Cet article suppose que le connecteur est ajouté à votre claude.ai : voir [Créer un dossier de société avec Claude](creer-un-dossier-avec-claude.md). Claude agit **avec vos droits, et pas plus** : il ne voit que vos classes et vos distributions, et un administrateur n’a rien de plus par ce chemin.

## Ce que Claude lit de vos classes

- **Le panorama** : vos classes de l’année, leur effectif, vos distributions et les missions données.
- **L’activité** : des chiffres, **sans aucun nom** : étudiants actifs par jour, copies non commencées, en cours, bloquées, rendues ou en retard, tâches faites, niveaux décidés, écarts les plus fréquents. C’est la bonne première question : « Où en est ma classe de BTS 1 ? »
- **La liste d’une classe** et **l’avancement par copie** : ici seulement, Claude voit **les noms des étudiants**. Il lit l’état de chaque copie (pas commencée, en cours, bloquée depuis, rendue, en retard), les tâches faites et les écarts que la correction comparée relève, avec le détail d’une copie si vous le demandez.

Une copie est **en retard** quand elle est rendue après l’échéance, ou pas rendue alors que l’échéance est passée. Elle est **bloquée** quand l’étudiant n’avance plus depuis un moment.

Claude ne lit **jamais le contenu du dossier d’un étudiant** (ses écritures, ses pièces, ses états) ni **aucune épreuve d’examen**. Les noms lui servent à vous répondre : il ne doit pas les recopier dans un dossier ni dans un énoncé.

## Distribuer un modèle à une classe

Seul un modèle **publié** se distribue. Dites par exemple : « Distribue le modèle Cycles Pédalor à ma classe de BTS 1, un dossier par étudiant. » Claude vous montre d’abord le **récapitulatif** : les copies à faire, les étudiants écartés et pourquoi, la date de départ des dossiers. **Rien ne part tant que vous n’avez pas dit oui.** Les copies se préparent ensuite en arrière-plan, et Claude vous dit où elles en sont. Une distribution se fait aussi par groupes ; vous nommez les groupes et leurs membres.

## Créer une mission et la donner

Dites à Claude ce que la mission doit faire travailler : une TVA de mars à déclarer, une clôture à valider… Il écrit la mission (énoncé, pièces, erreurs glissées, tâches) et **le corrigé sous forme de gestes** que Peyra joue lui-même dans une copie, en arrière-plan : le corrigé enregistré est celui de Peyra, pas un texte de Claude. Une mission **ne se modifie par Claude que tant qu’elle n’a jamais été donnée** ; ensuite, l’écran garde la main.

### Relire le corrigé

C’est **votre** geste, à l’écran, jamais celui de Claude. Sur la mission, l’onglet **Corrigé** annonce « Corrigé enregistré par Claude, à relire » : lisez les écritures et les pièces attendues, ouvrez au besoin le dossier du corrigé, puis cliquez sur **J’ai relu le corrigé**. Tant que ce n’est pas fait, la mission ne se donne pas, ni à l’écran ni par Claude. Si Claude refait le corrigé, la relecture est à refaire.

### Donner la mission

Claude montre d’abord le récapitulatif (classe, copies concernées, mission remplacée, échéance), puis attend votre accord. Sans échéance précisée, elle est proposée à quelques jours de là, selon la mission.

Pour une mission qui date le dossier (la TVA d’un mois, par exemple), si Claude vous dit que la mission est refusée, c’est souvent qu’il faut la dater du dernier jour du mois : demandez-lui de la reprendre.

## Ce que Claude ne fait pas

- **Il n’évalue pas** : ni niveau, ni commentaire, ni publication d’une correction. [Corriger par comparaison](correction-par-comparaison.md) reste votre geste.
- **Il ne supprime rien** : ni modèle, ni distribution, ni mission.
- **Il n’envoie pas de pièce, ne déplace pas de date, ne remet pas un dossier à l’état de départ.** Voir [Suivre une mission en direct](suivre-une-mission.md) et [Points de restauration](points-de-restauration.md).
- **Il ne partage pas un modèle avec un collègue** : ce geste reste à l’écran.
- **Il ne touche à aucun examen.**

## Les limites

Les écritures sur les classes (distribuer, créer, modifier ou donner une mission) sont limitées à **trente par heure** et par enseignant ; les récapitulatifs, sans effet, ne comptent pas. Les lectures ne sont pas limitées. Tout ce que Claude fait est signé dans la piste d’audit du dossier : « via Claude, connexion n° … ».
