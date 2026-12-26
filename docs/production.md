# Peyra en production

Le guide de l'administrateur : installer, mettre à jour, sauvegarder, restaurer, changer un secret,
passer à l'année suivante, surveiller et réparer. Chaque commande qui s'y trouve a été rejouée dans la
pile de développement (ou, pour le serveur, décrite d'après ses fichiers) ; ce qui n'existe pas encore
y est dit à l'endroit concerné (« Supervision et alertes »).

| Je veux… | Section |
|---|---|
| installer Peyra pour la première fois | « Premier déploiement » |
| livrer une nouvelle version | « Mise à jour », « Le journal des versions » |
| savoir si tout va bien | « Vérifier que tout va bien » |
| sauvegarder, ou restaurer après un incident | « Sauvegarde », « Restauration » |
| changer un mot de passe ou une clé | « Changer un secret » |
| passer à la nouvelle année scolaire | « Passage d'année » |
| mettre à jour les taux et plafonds | « Les millésimes réglementaires » |
| comprendre ce que fait le serveur la nuit | « Tâches planifiées » |
| réparer une panne | « Supervision et alertes », « En cas de panne », « Diagnostics » |

## Vue d'ensemble

```
navigateur ──HTTPS──▶ nginx (machine de Formatool) ──HTTP :8080──▶ machine de Peyra
                                                                   ├─ php     FrankenPHP + Caddy + hub Mercure
                                                                   ├─ worker  tâches planifiées (Symfony Scheduler)
                                                                   └─ gotenberg  rendu des PDF
php, worker ──▶ serveur MariaDB de Formatool (base pgi_mngmt)
php, worker ──▶ annuaire de l'établissement (celui de Formatool, Samba AD), en lecture
```

- **nginx termine TLS** et possède le nom public (`pgi.beaupeyrat.org` dans ces exemples). Le
  conteneur `php` ne sert qu'en HTTP, sur un seul port publié (8080), pour tout nom d'hôte :
  `compose.prod.yaml` fixe `SERVER_NAME=:80` et `CADDY_GLOBAL_OPTIONS=auto_https off`. Ne mettez
  jamais le nom de domaine dans `SERVER_NAME` : Caddy écouterait alors sur 443, même sans HTTPS
  automatique, et plus rien ne répondrait à nginx.
- **L'adresse publique** vient de `PUBLIC_URL`, exportée par `deploy-prod.sh` : elle donne les
  liens absolus (`DEFAULT_URI`) et l'adresse du hub Mercure. Sans elle, Compose refuse de démarrer.
- **Aucun service de base de données** dans la pile : Peyra utilise le serveur MariaDB de
  Formatool (11.8.6), avec sa base `pgi_mngmt` et son utilisateur `user_pgi`, qui a tous les droits
  sur cette base et aucun ailleurs. Rien dans Peyra ne crée de base ni ne donne de droit : le point
  d'entrée de `php` joue seulement les migrations, et `worker` ne migre pas.
- **Peyra n'envoie aucun courriel** et n'appelle aucun service extérieur réel.

## Prérequis

Sur la machine de Peyra :

- Linux, Docker Engine et Docker Compose **2.24 ou plus récent** (`compose.prod.yaml` utilise
  `!override`), `git`, `curl` ;
- un clone du dépôt (`git clone https://github.com/DrakanAethril/Peyra.git /srv/peyra`, par
  exemple), sur la branche `main` ;
- le pare-feu : le port **8080 ouvert à la seule adresse de la machine nginx**. Ouvert à tous, il
  permettrait de contourner nginx, et d'envoyer à Peyra des en-têtes `X-Forwarded-*` qu'il croit.

Ailleurs :

- sur le serveur MariaDB : la base `pgi_mngmt` et l'utilisateur `user_pgi` (déjà créés), joignables
  depuis la machine de Peyra ;
- dans l'annuaire : un compte de service en lecture pour Peyra, et les groupes `teacher`,
  `staff`, `staff-lead`, `student`, `cg-1`, `cg-2` (ceux dont Formatool tire déjà ses rôles) ;
- sur la machine nginx : le bloc `server` ci-dessous, et un certificat pour le nom public ;
- le DNS : le nom public pointe vers nginx.

## Les fichiers du serveur

Trois fichiers vivent à la racine du clone, **jamais dans git** (`.gitignore`) ni dans l'image
(`.dockerignore`) :

| Fichier | Rôle |
|---|---|
| `deploy-prod.sh` | le déploiement, ci-dessous ; des valeurs propres à la machine, aucune secrète |
| `.env.prod.local` | les secrets et réglages, depuis le gabarit versionné `.env.prod.local.example` (droits 600) |
| `certs/ldap-ca.pem` | le certificat d'autorité de l'annuaire (LDAPS), le même que celui de Formatool |

Et un quatrième sur la machine nginx : le bloc `server`.

### `.env.prod.local`

Copiez le gabarit et remplissez chaque valeur vide :

```console
cp .env.prod.local.example .env.prod.local && chmod 600 .env.prod.local
```

Le gabarit nomme **toutes** les variables que l'application lit et que Compose ne fixe pas lui-même
(un test, `ProductionConfigurationTest`, échoue si l'application en lit une qu'il ne nomme pas).
Quelques règles :

- Compose lit ce fichier, pas Symfony : écrivez un secret **entre apostrophes** (`'…'`), sinon un
  `$`, un `#` ou une espace y sont interprétés.
- `APP_SECRET`, `MERCURE_PUBLISHER_JWT_KEY` et `MERCURE_SUBSCRIBER_JWT_KEY` : `openssl rand -hex 32`
  chacun, deux clés Mercure différentes.
- `DATABASE_URL` : dans le mot de passe, encodez `@ : / # ? %` (`%40`, `%3A`…).
- L'annuaire : les mêmes valeurs que le `.env.prod.local` de Formatool (hôte, port, chiffrement,
  base, compte de service). Les valeurs par défaut du gabarit sont celles d'un Samba AD :
  `sAMAccountName`, groupes `group`, identifiant stable `objectGUID`, LDAPS sur 636.
- `TRUSTED_PROXIES` : l'adresse de la machine nginx **telle que Peyra la voit** (voir
  « Diagnostics »), ou `REMOTE_ADDR` si le pare-feu ferme bien le port 8080 à tout autre.
- `PEYRA_ADMIN_LOGINS` : les identifiants des premiers administrateurs ; les autres se désignent
  dans Peyra (Paramètres › Administration).
- `FORMATOOL_URL` : l'adresse de Formatool, sans chemin. Elle dessine l'entrée « Formatool » du menu
  de l'avatar et le lien « Mot de passe oublié » de la connexion : Peyra ne gère aucun mot de
  passe, et la procédure est celle de Formatool (sa connexion par lien envoyé par courriel,
  `/login/magic-link`, puis le changement de mot de passe dans le profil Formatool).
  `PEYRA_PASSWORD_HELP_URL` ne sert que si la procédure est ailleurs.
- Les fichiers des dossiers (pièces, documents produits) : `PEYRA_STORAGE=s3` et les `S3_*`, tels
  que Terraform les donne (« Le compartiment S3 (Terraform) », ci-dessous) : un compartiment propre à
  Peyra, privé, et un utilisateur IAM qui n'a de droits que sur lui. `S3_ENDPOINT` reste vide (il ne
  sert que pour un service compatible S3 autre qu'AWS) ; des clés vides laisseraient le SDK chercher
  ses identifiants ailleurs (rôle d'une instance AWS), ce qui n'est pas le cas ici. À défaut de
  compartiment, `PEYRA_STORAGE=local` écrit dans le volume `app_storage` de la machine, partagé par
  `php` et `worker` : il faut alors le sauvegarder (« Sauvegarde »). Un envoi est refusé au-delà de
  20 Mo, avec une phrase, sous les 64 Mo de PHP et de nginx.

### `certs/ldap-ca.pem`

```console
mkdir -p certs && cp /chemin/vers/ldap-ca.pem certs/ldap-ca.pem
```

`compose.prod.yaml` monte `certs/` en lecture seule sur `/etc/peyra/certs` dans `php` et `worker` ;
`LDAP_TLS_CA_CERT_PATH=/etc/peyra/certs/ldap-ca.pem`. Pour un annuaire en LDAP non chiffré, laissez
la variable vide (port 389, `LDAP_ENCRYPTION=none`) : le dossier peut alors manquer.

### `deploy-prod.sh`

Il exporte ce que Compose substitue dans `compose.prod.yaml` (`PUBLIC_URL`, `HTTP_PORT`, la
version), met le clone exactement sur `origin/main`, construit l'image, démarre la pile et vérifie
`/health`. Adaptez `PUBLIC_URL` (et `HTTP_PORT` si 8080 est pris), puis `chmod 700 deploy-prod.sh`.

```bash
#!/bin/bash
# Peyra, déploiement de production. Vit sur le serveur, à la racine du checkout, jamais dans git
# (voir .gitignore) : il porte des valeurs propres à la machine, aucune secrète. Les secrets sont
# dans .env.prod.local, à côté de lui (gabarit : .env.prod.local.example). docs/production.md
# l'explique ligne à ligne.
#
# Ces variables doivent être exportées AVANT que Compose ne lise ses fichiers : il substitue les
# ${…} de compose.prod.yaml depuis l'environnement du shell, jamais depuis .env.prod.local.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

# L'adresse que les gens tapent. nginx (une autre machine, celle de Formatool) termine TLS et
# possède le nom ; le conteneur ne la déduit de rien d'autre (liens absolus, Mercure).
export PUBLIC_URL="https://pgi.beaupeyrat.org"

# Le seul port publié : HTTP, que le nginx de l'établissement atteint par
# `proxy_pass http://<cette machine>:8080`. Pare-feu : ouvert à la seule adresse de nginx, sinon on
# contourne nginx et la liste des proxys de confiance (TRUSTED_PROXIES).
# Le reste (SERVER_NAME=:80, Caddy sans HTTPS, en-têtes) est fixé par compose.prod.yaml.
export HTTP_PORT=8080

BRANCH="${DEPLOY_BRANCH:-main}"

if [ ! -f .env.prod.local ]; then
    echo "ERREUR : .env.prod.local est absent (voir .env.prod.local.example)." >&2
    exit 1
fi
# LDAPS : le certificat d'autorité de l'annuaire, monté depuis certs/ (voir docs/production.md).
if grep -q '^LDAP_TLS_CA_CERT_PATH=/etc/peyra/certs/' .env.prod.local && [ ! -f certs/ldap-ca.pem ]; then
    echo "ERREUR : LDAP_TLS_CA_CERT_PATH désigne certs/ldap-ca.pem, qui est absent." >&2
    exit 1
fi

# Le checkout du serveur ne diverge jamais de git : on jette toute dérive locale, puis on se met
# à jour. deploy-prod.sh, .env.prod.local et certs/ sont ignorés par git, ils ne sont pas touchés.
git fetch --prune origin
git checkout "$BRANCH"
git reset --hard "origin/$BRANCH"
# La version affichée dans « À propos » : le commit déployé.
PEYRA_VERSION="$(git rev-parse --short HEAD)"
export PEYRA_VERSION

COMPOSE="docker compose -f compose.yaml -f compose.prod.yaml"

$COMPOSE build --pull --no-cache
# `up --wait` attend que `php` soit sain. Son point d'entrée joue les migrations avant de démarrer ;
# `worker` ne part qu'ensuite et ne migre pas. Les arguments du script sont transmis (ex. un service).
$COMPOSE up --wait --remove-orphans "$@"

# Après un déploiement qui ajoute des valeurs réglementaires ou des articles d'aide.
$COMPOSE exec -T php bin/console app:regulatory:sync --no-interaction || echo "AVERTISSEMENT : app:regulatory:sync a échoué ; les millésimes réglementaires ne sont pas à jour (voir ses messages ci-dessus)."

# Le site répond-il vraiment, vu de la machine ? (nginx et le DNS se vérifient de l'extérieur.)
if curl -fsS -o /dev/null "http://127.0.0.1:${HTTP_PORT}/health"; then
    echo "Peyra ${PEYRA_VERSION} est en ligne."
else
    echo "ERREUR : /health ne répond pas sur le port ${HTTP_PORT}." >&2
    $COMPOSE ps
    exit 1
fi

docker image prune -f >/dev/null
```

### Le bloc `server` de nginx

Sur la machine nginx, à côté de celui de Formatool. `IP_MACHINE_PEYRA` est l'adresse privée de la
machine de Peyra ; les chemins des certificats sont à adapter.

```nginx
# Peyra derrière le nginx de l'établissement, celui qui sert déjà Formatool, sur une AUTRE machine.
# À ajouter à sa configuration. À adapter : chemins des certificats, et IP_MACHINE_PEYRA (l'adresse
# privée de la machine de Peyra, jamais écrite dans le dépôt).
# Sur la machine de Peyra : le port 8080 n'est ouvert qu'à l'adresse de ce nginx (pare-feu).

server {
    listen 80;
    listen [::]:80;
    server_name pgi.beaupeyrat.org;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name pgi.beaupeyrat.org;

    ssl_certificate     /etc/letsencrypt/live/pgi.beaupeyrat.org/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/pgi.beaupeyrat.org/privkey.pem;

    # Doit couvrir la taille maximale d'envoi de Peyra (pièces, FEC, archives). Trop bas, nginx
    # répond 413 avant que l'application ne puisse dire quoi que ce soit.
    client_max_body_size 64m;

    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host  $host;
    proxy_set_header X-Forwarded-Port  $server_port;

    # Mercure (suivi en direct) : un flux tenu ouvert. Pas de tampon, délais longs.
    location /.well-known/mercure {
        proxy_pass http://IP_MACHINE_PEYRA:8080;
        proxy_set_header Connection "";
        proxy_buffering off;
        proxy_cache off;
        proxy_read_timeout 24h;
        proxy_send_timeout 24h;
        chunked_transfer_encoding on;
    }

    # Le connecteur Claude : un message JSON-RPC par requête POST, sans flux tenu ouvert. Un morceau de
    # dossier fait 1 Mo de JSON au plus ; 2 Mo laissent la place de l'enveloppe, et rien de plus.
    location = /mcp {
        proxy_pass http://IP_MACHINE_PEYRA:8080;
        proxy_set_header Connection "";
        client_max_body_size 2m;
        # « Revenir avant un morceau » rejoue un point d'étape pendant la requête.
        proxy_read_timeout 120s;
    }

    location / {
        proxy_pass http://IP_MACHINE_PEYRA:8080;
        proxy_set_header Connection "";
        # Les PDF lourds (liasse, archive du dossier) et les distributions peuvent prendre du temps.
        proxy_read_timeout 120s;
    }
}
```

Ce qui compte dans ce bloc :

- **Les en-têtes `X-Forwarded-*`** disent à Peyra qui est le client et qu'il est venu en HTTPS. Peyra
  ne les croit que de `TRUSTED_PROXIES` ; sans eux, le journal des connexions et les limiteurs de
  tentatives ne voient que nginx, et le cookie de session perd sa sûreté (la production le force de
  toute façon `secure`, `SameSite=Lax`).
- **Mercure** (le suivi de la classe en direct) tient une connexion ouverte : sans tampon
  (`proxy_buffering off`), en HTTP/1.1 avec `Connection ""`, délais longs.
- **La taille des envois** a trois plafonds, du plus extérieur au plus intérieur : nginx
  (`client_max_body_size 64m`), PHP (`upload_max_filesize = 64M`, `post_max_size = 65M`, dans
  `frankenphp/conf.d/10-app.ini`), puis la politique d'envoi de Peyra, qui refuse avec un message.
  PHP est réglé à la hauteur de nginx : tout ce que nginx laisse passer atteint Peyra, qui sait dire
  pourquoi il refuse. En dessous, PHP jetterait le corps sans rien dire (FrankenPHP répond alors 200
  avec une page HTML, comme Formatool l'a constaté). On change les trois ensemble ou aucun.
- **Le dépôt des exports Sage d'une classe** envoie un fichier par étudiant en une seule requête :
  `max_file_uploads = 100` (le défaut de PHP, 20, jetterait les suivants sans rien dire). Mesuré pour
  35 étudiants (étape 8.11) : 4 Mo pour les exports d'un trimestre de Menuiserie Vasseur, 17 Mo pour
  ceux d'une année entière (482 Ko chacun), bien sous les 64 Mo de nginx ; la fabrication des 35 dépôts
  prend une vingtaine de secondes, en tâche de fond. Une classe dont les exports dépasseraient 64 Mo
  (un fichier en compte 10 Mo au plus) se dépose en deux envois, le premier confirmé avant le second.
- **Le connecteur Claude** (`location = /mcp`) a son propre plafond, **2 Mo** : le validateur refuse
  un morceau de plus de 1 Mo de JSON, et le connecteur ne reçoit jamais de fichier. Ce bloc n'ouvre rien
  de plus : l'autorisation (`/oauth/…`) et les métadonnées (`/.well-known/oauth-…`) passent par
  `location /` comme le reste de l'application, et claude.ai appelle depuis ses propres adresses
  (`160.79.104.0/21`), en entrée seulement - Peyra n'appelle jamais Anthropic. Les quotas (écritures,
  validations, écritures sur les classes, par enseignant et par heure) sont ceux de Peyra, pas de
  nginx : un refus de quota est une réponse JSON lisible par le modèle, jamais une page 429.
- **HSTS** est envoyé par Peyra lui-même (`compose.prod.yaml`) ; nginx n'a pas à l'ajouter.

## Le compartiment S3 (Terraform)

Les fichiers des dossiers vont dans un compartiment S3 créé par la configuration Terraform du dépôt,
`infra/terraform/`. **Vous la lancez depuis votre propre machine**, avec votre profil AWS : ni la CI
ni la machine de Peyra n'ont de droits sur AWS, et aucune clé n'est écrite dans un fichier du dépôt.
Terraform lit la configuration, compare avec ce qui existe chez AWS, montre ce qu'il va faire
(`plan`), puis le fait quand vous le lui demandez (`apply`). Ce qu'il a créé, il le note dans un
fichier d'état, `infra/terraform/terraform.tfstate`, sur votre machine.

Ce qui est créé (dix ressources, dans la région choisie) :

| Ressource | Réglage |
|---|---|
| le compartiment | nom choisi (`bucket_name`) ; Terraform refuse de le détruire (`prevent_destroy`) |
| propriété des objets | « Bucket owner enforced » : les ACL sont désactivées, seuls les droits IAM comptent |
| blocage de l'accès public | les quatre cases cochées ; aucun fichier n'a d'adresse publique, pas de CloudFront |
| chiffrement | SSE-S3 (AES-256, clés gérées par S3, sans KMS) |
| versionnement | activé : un fichier supprimé ou remplacé reste récupérable |
| cycle de vie | les versions anciennes effacées après 90 jours (`noncurrent_version_days`), les envois inachevés après 7 ; **jamais un fichier courant** |
| politique du compartiment | HTTPS obligatoire, pour tous |
| utilisateur IAM `peyra-storage` | celui avec lequel Peyra se connecte, et sa clé d'accès |
| sa politique | `s3:ListBucket` sur le compartiment, `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject` sur ses objets, rien d'autre |

La politique de l'utilisateur est exactement ce que Peyra fait sur le compartiment : lire, écrire,
vérifier qu'un fichier existe et sa taille, lister les fichiers d'un dossier, copier un dossier,
supprimer. `tests/Service/Shared/Storage/S3BucketPolicyTest.php` la compare aux requêtes que le code
envoie réellement ; la CI vérifie que la configuration est bien formée (`terraform fmt`,
`terraform validate`). Ne sont pas accordés : effacer une version (cela viderait le filet du
versionnement), lire ou poser une ACL (Peyra n'en envoie aucune), régler le compartiment.

### Ce qu'il vous faut

- **Terraform 1.5 ou plus récent** sur votre machine (`terraform version`). Sur macOS :
  `brew tap hashicorp/tap && brew install hashicorp/tap/terraform` (le `terraform` du dépôt
  principal de Homebrew est arrêté à 1.5.7 : il convient aussi). Ailleurs :
  <https://developer.hashicorp.com/terraform/install>.
- **Un profil AWS** sur cette machine, dans `~/.aws/config` et `~/.aws/credentials`, qui a le droit
  de créer un compartiment S3 et de le régler, un utilisateur IAM, sa clé et sa politique (un profil
  d'administrateur du compte convient). Pour en créer un avec l'AWS CLI :
  `aws configure --profile <nom>`. Vérification, facultative : `aws sts get-caller-identity
  --profile <nom>` dit sur quel compte vous allez agir.
- Un clone du dépôt sur votre machine (pas besoin de la pile Docker de Peyra).
- Choisir le **nom du compartiment** : unique dans tout AWS, 3 à 63 caractères, minuscules,
  chiffres et tirets (par exemple `<établissement>-peyra-documents`). Il ne pourra plus changer.

### Renseigner les variables

```console
cd infra/terraform
cp terraform.tfvars.example terraform.tfvars
```

Ouvrez `terraform.tfvars` (ignoré par git) et remplissez :

| Variable | Valeur |
|---|---|
| `aws_profile` | le nom de votre profil AWS |
| `aws_region` | `eu-west-3` (Paris), sauf raison contraire ; c'est `S3_REGION` |
| `bucket_name` | le nom choisi ; l'exemple `exemple-peyra-documents` est refusé |
| `prefix` | à laisser vide : le compartiment est à Peyra seul (sinon un dossier terminé par `/`, auquel l'utilisateur est borné) |
| `iam_user_name`, `noncurrent_version_days`, `incomplete_upload_days` | facultatives, valeurs par défaut `peyra-storage`, 90, 7 |

### Créer le compartiment

Toujours depuis `infra/terraform` :

```console
terraform init
terraform plan -out=peyra.tfplan
```

`init` télécharge le fournisseur AWS de Terraform (la version notée dans `.terraform.lock.hcl`) dans
`.terraform/` ; il ne contacte pas AWS. `plan` lit votre compte AWS et écrit ce qu'il ferait dans
`peyra.tfplan`, sans rien changer. **Relisez-le** : la première fois, il doit finir par
`Plan: 10 to add, 0 to change, 0 to destroy.`, et ne lister que des créations (`+`) : le
compartiment, ses cinq réglages et sa politique, l'utilisateur, sa clé et sa politique. Une erreur à ce stade vient du profil (identifiants absents ou expirés, droits
manquants) ou du nom (déjà pris dans AWS : `BucketAlreadyExists` n'apparaîtra qu'à l'`apply`).
Puis :

```console
terraform apply peyra.tfplan
```

`apply` exécute exactement le plan relu, sans nouvelle question, et finit par
`Apply complete! Resources: 10 added, 0 changed, 0 destroyed.` suivi des sorties. Si le nom était
déjà pris (`BucketAlreadyExists`), Terraform a pu créer une partie du reste, l'utilisateur IAM par
exemple, et l'a noté dans son état : changez `bucket_name`, puis recommencez `plan` et `apply`, qui
ne créent que ce qui manque.

### Recopier les sorties dans `.env.prod.local`

Les sorties portent le nom des variables de Peyra. `terraform output` les affiche, la clé secrète
masquée (`<sensitive>`) ; le bloc complet, clé secrète comprise, prêt à coller :

```console
terraform output -raw env_prod_local
```

```
PEYRA_STORAGE=s3
S3_BUCKET=<le nom choisi>
S3_PREFIX=
S3_REGION=eu-west-3
S3_ACCESS_KEY_ID=AKIA…
S3_SECRET_ACCESS_KEY=…
S3_ENDPOINT=
```

Sur la machine de Peyra, dans `.env.prod.local`, **remplacez** les lignes du bloc
`###> peyra/storage ###` par celles-ci (ne les ajoutez pas à la suite : une variable écrite deux fois
prête à confusion), puis relancez `./deploy-prod.sh`, qui recrée `php` et `worker` avec ces valeurs.
Faites passer la clé secrète par un canal sûr (une session SSH, pas un courriel ni une messagerie).
Une valeur seule se lit aussi : `terraform output -raw S3_SECRET_ACCESS_KEY`.

### Le fichier d'état

`infra/terraform/terraform.tfstate` est ce qui permet à Terraform de modifier plus tard ce qu'il a
créé. **Il contient la clé secrète en clair.** Gardez-le (il est ignoré par git ; ne le supprimez
pas), et sauvegardez-le chiffré avec les autres fichiers secrets du serveur. Le perdre ne touche pas
au compartiment, mais Terraform ne le connaîtrait plus (il faudrait le réimporter, `terraform
import`). `peyra.tfplan` peut être supprimé après l'`apply`.

### Plus tard

- **Vérifier que rien n'a dérivé** : `terraform plan` doit répondre `No changes.`
- **Changer un réglage** (durée de conservation des versions, par exemple) : modifiez
  `terraform.tfvars`, puis `terraform plan -out=peyra.tfplan`, relecture, `terraform apply
  peyra.tfplan`. Un plan qui annonce `destroy` ou `must be replaced` sur le compartiment est refusé
  par Terraform lui-même (`prevent_destroy`) : c'est voulu, ce serait la perte de tous les fichiers.
- **Changer la clé d'accès** (une clé exposée, ou par hygiène) : `terraform plan
  -replace=aws_iam_access_key.storage -out=peyra.tfplan`, relecture, `terraform apply peyra.tfplan`,
  puis recopier les deux nouvelles valeurs `S3_ACCESS_KEY_ID` et `S3_SECRET_ACCESS_KEY` et relancer
  `./deploy-prod.sh`. L'ancienne clé cesse de fonctionner dès l'`apply`.
- **Récupérer un fichier supprimé** (dans les 90 jours) : console AWS, le compartiment, « Afficher
  les versions », supprimer le marqueur de suppression du fichier.
- Terraform refuse de détruire le compartiment, même par `terraform destroy`. Le supprimer vraiment
  est un geste à faire exprès : retirer le bloc `prevent_destroy` de `bucket.tf`, vider le
  compartiment (versions comprises), puis `terraform destroy`.

## Premier déploiement

1. Sur la machine nginx : le bloc `server`, le certificat, `nginx -t && systemctl reload nginx`.
2. Sur la machine de Peyra : cloner le dépôt, ouvrir le port 8080 à nginx seul.
3. Créer le compartiment S3 depuis votre machine (« Le compartiment S3 (Terraform) », ci-dessus).
   Créer `.env.prod.local` (ci-dessus, avec les sorties de Terraform), déposer `certs/ldap-ca.pem`,
   écrire `deploy-prod.sh`.
4. Lancer `./deploy-prod.sh`. Il construit l'image (plusieurs minutes la première fois), démarre
   `php`, qui attend la base puis joue les migrations, puis `worker` et `gotenberg`, et finit par
   « Peyra <commit> est en ligne. »
5. Vérifier l'annuaire avec un compte réel (les variables à exporter d'abord : « Diagnostics ») :

   ```console
   dc exec php bin/console app:ldap:check <identifiant>
   ```

   La commande dit si l'annuaire répond, si le compte de service se lie, et comment Peyra lit la
   personne : son DN, l'attribut d'où vient son identifiant stable (`objectGUID` attendu), son nom,
   ses groupes, et ce que la règle d'entrée en ferait. Elle n'affiche aucun secret.
6. Installer le dossier de démonstration, Menuiserie Vasseur SARL, premier dossier modèle de la
   bibliothèque commune (une seule fois : la commande ne remplace jamais un modèle installé, et
   `deploy-prod.sh` ne la lance pas, pour qu'un modèle qu'un administrateur a supprimé ne revienne
   pas ; sur une base neuve, la remise à zéro de décembre 2026 l'a déjà installé au premier démarrage,
   voir « Mise à jour ») :

   ```console
   dc exec php bin/console app:demo:install
   ```
7. Se connecter sur `https://pgi.beaupeyrat.org` avec un identifiant de `PEYRA_ADMIN_LOGINS`, puis,
   dans Paramètres › Administration : l'année scolaire, les classes, la correspondance des groupes
   de l'annuaire avec les classes. Les étudiants sont placés à leur première connexion.
8. Ouvrir Paramètres › Administration › Journal des connexions : la colonne « Adresse » doit montrer
   l'adresse du poste, pas celle de nginx (voir « Diagnostics »).

## Mise à jour

```console
./deploy-prod.sh
```

Le script jette toute modification locale du clone, se place sur `origin/main`, reconstruit sans
cache, redémarre (les sessions survivent : elles sont sur un volume), joue les migrations nouvelles,
installe les millésimes réglementaires du dépôt (`app:regulatory:sync`, ci-dessous) et vérifie
`/health`. Avant une mise à jour qui porte des migrations, faites une sauvegarde de la
base (ci-dessous) : on ne revient pas en arrière sur une migration jouée.

### La remise à zéro de décembre 2026 (une seule fois)

Décision de l'utilisateur du 2026-12-08 : Peyra était encore à l'essai sur les dossiers. Au premier
démarrage de `php` après le déploiement qui la porte, son point d'entrée lance, **juste après les
migrations et en production seulement** (`APP_ENV=prod` ; jamais en développement, en test ni en CI),
`app:release:reset-dossiers` : toutes les distributions sont retirées, épreuves commencées comprises,
avec leurs dossiers d'étudiant et de groupe, leurs points de restauration, leurs dépôts Sage, les
missions données, leur suivi et leurs corrections ; puis les deux modèles Menuiserie Vasseur de la
bibliothèque commune sont supprimés et réinstallés comme par `app:demo:install` (ils portent ainsi la
convention 3222). Restent : les comptes, les classes, les années, les modèles des enseignants, leurs
missions et leurs corrigés (une mission jouée sur l'ancien Vasseur reste, « sur un dossier modèle
supprimé »), et le journal d'audit. Rien n'est à lancer à la main.

Elle prend une à deux minutes avant que Caddy ne démarre : le contrôle de santé de `php` ne compte
qu'après dix minutes (`start_period` de `compose.prod.yaml`), `up --wait` attend donc sans échouer.
Faite, elle s'inscrit dans la table `release_task` et ne fait plus rien aux démarrages suivants. Un
échec est journalisé au niveau `error` (`dc logs php`) et **n'empêche pas le site de démarrer** ; le
démarrage suivant (`dc restart php`, ou le prochain `./deploy-prod.sh`) la reprend là où elle s'est
arrêtée. Pour savoir où elle en est :

```console
dc exec php bin/console app:release:reset-dossiers --dry-run   # « déjà faite », ou ce qu'elle effacerait
```

### La suppression des missions orphelines (une seule fois)

Décision de l'utilisateur du 2026-12-08 : les missions restées « sur un dossier modèle supprimé » (celles
jouées sur l'ancien Menuiserie Vasseur, que la remise à zéro a gardées) sont supprimées avec leurs
corrigés. Par le même mécanisme, juste **après** `app:release:reset-dossiers` et en production
seulement, le point d'entrée lance `app:release:delete-orphan-missions` : toute mission dont le dossier
modèle n'existe plus (ou n'est plus un modèle) part, avec son corrigé et le dossier où l'enseignant l'a
joué. Aucune autre mission n'est touchée, ni un modèle, ni une classe ; une mission orpheline encore
donnée à une distribution, ou sujet d'une épreuve, est gardée (le travail des étudiants dessus reste).
Faite, elle s'inscrit dans `release_task` avec la liste des missions supprimées ou gardées ; un échec
est journalisé au niveau `error` sans empêcher le démarrage, et le démarrage suivant la reprend.

```console
dc exec php bin/console app:release:delete-orphan-missions --dry-run   # « déjà faite », ou chaque mission orpheline et son sort
```

### Les cas d'entreprise de la bibliothèque (une seule fois chacun)

Les cas livrés avec le dépôt (`fixtures/cases/` : Expertise Trois Rivières, Alvéole Ingénierie, Auberge des
Hautes-Fourmes et Le Panier des Sucs, deux modèles chacun) s'installent seuls dans la bibliothèque commune au
premier démarrage qui les porte, après les migrations et en production seulement (`app:release:install-cases`). C'est long (une à deux minutes par cas, une centaine de
PDF) : l'installation tourne **à côté du site**, qui répond sans l'attendre ; les modèles apparaissent
dans la bibliothèque chacun une fois complet. Rien de ce qui existe n'est touché : ni Menuiserie
Vasseur, ni les distributions, ni les missions, ni les modèles des enseignants.

Installé, un cas s'inscrit dans `release_task` : les démarrages suivants ne font rien, et un modèle
qu'un administrateur supprime ne revient pas. Un modèle qui échoue ou dont le conteneur est arrêté en
cours de route ne laisse aucun dossier dans la base ; l'installation est essayée trois fois à une minute
d'intervalle, puis reprend au démarrage suivant (`dc restart php`), sans refaire le modèle déjà complet.
Un échec est journalisé au niveau `error`. Un conteneur tué net peut laisser quelques Mo de fichiers
que plus rien ne nomme, sous `dossiers/<numéro>/` du stockage : sans effet.

```console
dc exec php bin/console app:release:install-cases --dry-run   # « déjà installé », ou les cas qui restent
dc logs php | grep -A8 'Cas '                                 # ce que l'installation a fait
```

Une correction livrée après coup dans `fixtures/demo/` ou `fixtures/cases/` **n'entre pas** dans les modèles
déjà installés, ni dans les dossiers qui en viennent : des bulletins et des écritures y sont validés, des
corrigés enregistrés. Voir « Changer un modèle livré », plus bas.

La même tâche installe ensuite les versions actuelles de Menuiserie Vasseur et d'Expertise Trois Rivières dans une
base d'avant la version 2026.12.23.5, qui n'a que les anciennes ; une base plus récente les a déjà.

### Le remplacement des dix modèles livrés (une seule fois)

Décision de l'utilisateur du 2026-12-25 : les dix modèles des cinq sociétés livrées (Menuiserie Vasseur, Alvéole Ingénierie,
Auberge des Hautes-Fourmes, Le Panier des Sucs, Expertise Trois Rivières) sont corrigés, et remplacés en production. Juste
après les cas, à côté du site et en production seulement, le point d'entrée lance `app:release:replace-templates`, qui dans cet ordre :

1. installe la nouvelle version de chaque modèle, sous le même titre ;
2. refait dessus les 41 missions communes, avec leur corrigé ;
3. efface l'ancienne version et tout ce qui en vient : modèles copiés par des enseignants, distributions et leurs dossiers,
   épreuves, missions, points de restauration, dépôts Sage, archives à emporter, fichiers du stockage.

Restent, ligne à ligne : les comptes, les classes, les réglages, les valeurs saisies par un administrateur, ce qu'un
enseignant a créé sans partir d'un modèle livré (un dossier vide), la piste d'audit. **Tout le travail distribué à partir
d'un modèle livré est effacé.** **Aucune sauvegarde n'est demandée ni vérifiée** : si vous en voulez une, faites-la avant de déployer.

L'ancienne et la nouvelle ne se confondent pas, même après un arrêt : la clé de livraison d'un modèle porte sa version
(`alveole:first:2`). Une ancienne version porte la clé d'avant, ou aucune et la trace de son installation ; le titre ne
compte pas, renommée elle part quand même. Pendant l'opération, une dizaine de minutes, la bibliothèque montre les deux versions
d'un modèle sous le même titre. Rien ne part tant que la nouvelle n'est pas là. Un modèle qu'un administrateur a supprimé
ne revient pas : ce qu'il a laissé est alors gardé, nommé, et la tâche regarde de nouveau à chaque démarrage. Un doute est
gardé et nommé.

Le site reste ouvert : ce qu'un enseignant lance sur une ancienne version pendant qu'elle s'efface part aussi, dans le même passage.
Qui travaille à ce moment dans un dossier qui part attend quelques secondes, puis lit « Page introuvable ».

Chaque modèle, chaque mission, chaque effacement est une transaction : un conteneur arrêté en route se reprend au démarrage
suivant (trois essais à une minute d'intervalle avant cela), y compris pour les fichiers qu'une installation tuée net avait
écrits. Gotenberg indisponible, il en va de même : le modèle en cours n'est pas gardé, rien n'est effacé, l'essai suivant
reprend à ce modèle. À l'essai du 2026-12-25 (deux classes sur chaque modèle, 254 dossiers) : huit minutes et demie à côté
du site, 170 Mo.
Une base neuve, ou qui saute une version, reçoit directement la bonne version, et la tâche n'y efface rien.

```console
dc exec php bin/console app:release:replace-templates --dry-run   # « déjà remplacés le … », ou tout ce qui partirait et ce qui serait gardé
dc logs php | grep -A60 'nouvelle version'                          # ce qui a été fait
```

### L'effacement des anciennes versions (une seule fois)

Décision de l'utilisateur du 2026-12-24 : une seule version de chaque société. Après les cas et le remplacement ci-dessus,
avant les missions, à côté du site et en production seulement, le point d'entrée lance `app:release:delete-former-versions` : les
quatre modèles « … (ancienne version) » de Menuiserie Vasseur et d'Expertise Trois Rivières partent, avec tout ce qui en
vient — les modèles que des enseignants en ont copiés, les distributions et leurs dossiers, les épreuves, les missions et
leurs corrigés, les points de restauration, les dépôts Sage, les archives à emporter, les fichiers du stockage. Restent
les comptes, les classes, les réglages, les versions actuelles et ce qui en vient, Alvéole Ingénierie, Auberge des
Hautes-Fourmes, Le Panier des Sucs, les missions communes, et ce qu'un enseignant a créé sans partir d'une ancienne
version. La piste d'audit n'est jamais effacée.

Une ancienne version se reconnaît à la trace de son installation, pas à son titre : renommée ou modifiée, elle part
quand même ; déjà supprimée, ce qu'elle a laissé part. Quand la version actuelle s'appelait « … (version corrigée) »,
elle reprend le titre simple. Deux cas où rien ne part :

- **la version actuelle n'est pas dans la bibliothèque** : l'ancienne est gardée, et la tâche regarde de nouveau à chaque
  démarrage. Pour remettre la version actuelle : `app:demo:install` (Vasseur) ou `app:demo:install --case trois-rivieres`,
  l'ancienne carte ayant un autre titre ;
- **un doute** (rien ne dit de quel modèle, supprimé depuis, vient une distribution, une mission ou un dossier) : la
  ligne est gardée, et nommée dans la sortie et dans `release_task`.

Chaque modèle part avec tout ce qui en vient dans une seule transaction : un conteneur arrêté en route le laisse entier,
et le passage suivant reprend. Les fichiers partent une fois la base écrite ; si le stockage ne répond pas, le site
fonctionne et les fichiers partent au passage suivant (trois essais à une minute d'intervalle, puis le démarrage suivant).

```console
dc exec php bin/console app:release:delete-former-versions --dry-run   # « déjà effacées le … », ou tout ce qui partirait et ce qui serait gardé
dc logs php | grep -A40 'anciennes versions\|ancienne version'           # ce qui a été fait
```

La même sortie nomme les valeurs réglementaires au 01/12/2026 qu'un administrateur a saisies ; la tâche n'y touche pas.

### Changer un modèle livré

Depuis le 2026-12-24, un modèle livré qui change est **remplacé** : la bibliothèque n'en garde jamais deux versions.
Changer `fixtures/` ne suffit donc pas : dans la même version de Peyra, l'étape qui le change

1. ajoute la société à la liste de `App\Service\Dossier\Release\DeliveredVersions`, ou y monte son numéro (`demo` est
   Menuiserie Vasseur) : c'est le seul endroit qui dit ce qui est remplacé ;
2. si `app:release:replace-templates` a déjà été jouée en production, donne un nouveau nom à ses trois tâches
   (`TemplateReplacement::TASK`, `FILES_TASK`, `START_TASK`), pour qu'elle le soit de nouveau.

La commande fait le reste : la nouvelle version, ses missions communes, l'effacement de l'ancienne et de tout ce qui en
vient. Ce dernier point efface le travail fait sur les dossiers distribués : il vaut tant que Peyra n'est pas utilisé en
classe. Une fois des classes au travail, la question se repose à l'utilisateur avant de toucher à la liste.

### Les missions de la bibliothèque commune (une seule fois chacune)

Les missions des sociétés livrées (`fixtures/`) s'installent avec leur corrigé dans Bibliothèque › Missions,
« Bibliothèque commune », juste après les modèles et de la même façon : à côté du site, en production seulement, à
faible priorité (`app:release:install-missions`). Elles sont 41 : 14 pour Menuiserie Vasseur, 7 pour Expertise Trois
Rivières, 8 pour Alvéole Ingénierie, 6 pour l'Auberge des Hautes-Fourmes et 6 pour Le Panier des Sucs. Mesuré (à 29 missions) : une minute sur une
machine de développement. Elles n'ont pas
d'auteur : chaque enseignant les lit, les donne à ses classes et les duplique, personne ne les modifie. **Rien n'est
donné à une classe.**

Chaque mission a sa ligne dans `release_task` et sa transaction : aucune n'apparaît sans son corrigé, un second
passage n'ajoute rien, une mission qu'un administrateur supprime (bouton « Supprimer » de la mission) ne revient pas. Une
mission dont le modèle est absent ou a été modifié est « en attente » et recherchée au démarrage suivant ; un échec
n'arrête pas les autres et est repris comme pour les cas.

Tant qu'une mission manque, la commande installe d'abord les millésimes réglementaires (la même chose que
`app:regulatory:sync`, que `deploy-prod.sh` ne lance qu'ensuite) : une mission peut ainsi lire une valeur nouvelle. Une
valeur saisie par un administrateur n'est pas touchée.

Mémoire mesurée pendant l'installation (images de production, base remplie) : `php` 355 Mo au plus, `gotenberg` 360 Mo,
la base 500 Mo, `worker` 50 Mo (125 Mo pendant qu'une classe se prépare), sans arrêt faute de mémoire. Compter 1 Go libre
sur le serveur avant de livrer (`free -h`), 2 Go pour être tranquille.

```console
dc exec php bin/console app:release:install-missions --dry-run   # les missions qui restent
```

### Les millésimes réglementaires

Les taux, plafonds, seuils et barèmes que les calculs lisent à la date du dossier sont versionnés
dans `config/regulatory/<année>.yaml`, avec leur source officielle et leur marque « vérifiée ».
`app:regulatory:sync` (lancé par `deploy-prod.sh` après chaque démarrage) les installe dans la base
**en n'ajoutant que des lignes** : une valeur absente est ajoutée, une valeur que le fichier a changée
est ajoutée de nouveau et remplace l'ancienne pour tout calcul (l'ancienne reste dans l'historique),
une valeur qu'un administrateur a saisie depuis sous Paramètres › Paramètres réglementaires n'est
jamais écrasée (la commande la signale « conservée »). Un fichier fautif n'installe rien et la
commande dit pourquoi, ligne par ligne. Elle peut être relancée sans risque ; `--dry-run` dit ce
qu'elle ferait sans rien écrire :

```console
dc exec php bin/console app:regulatory:sync --dry-run
```

**Chaque début d'année** (le SMIC, les plafonds de la sécurité sociale, les seuils de TVA et les taux
de cotisations changent le plus souvent au 1er janvier, parfois en cours d'année) :

1. Lisez, dans Paramètres › Paramètres réglementaires, les valeurs de l'année : chacune porte sa
   source, le jour où elle a été lue et la marque « vérifiée » ou non. Une valeur non vérifiée est à
   contrôler sur la page officielle avant l'usage en classe.
2. Pour une valeur isolée, un administrateur la saisit dans l'écran (nouvelle ligne avec sa date
   d'effet) : elle prime sur le fichier et la synchronisation ne la touche plus.
3. Pour tout un millésime, ajoutez `config/regulatory/<année>.yaml` dans le dépôt (le gabarit et la
   description d'une entrée sont en tête de `2026.yaml`), faites-le relire, fusionnez-le : le
   prochain `./deploy-prod.sh` l'installe. Une valeur dont on connaît déjà le changement de l'an
   prochain a sa place dans le fichier courant, avec sa date d'effet.
4. Après le déploiement, `dc exec php bin/console app:regulatory:sync --dry-run` ne doit plus rien
   annoncer à installer ; les valeurs « conservées » sont celles qu'un administrateur a saisies.

**Le SMIC du 1er décembre 2026** (12,51 €, et 4,39 € pour le minimum garanti) ne vaut que pour les
dossiers créés depuis sa livraison. Menuiserie Vasseur, Expertise Trois Rivières, Alvéole Ingénierie,
leurs copies à venir et tous les dossiers qui existaient déjà gardent les valeurs relevées le
30/11/2026 jusqu'au 31/12/2026 : leurs missions et leurs corrigés ne changent pas. Une valeur saisie
par un administrateur s'applique, elle, à tous les dossiers, ceux-là compris : ne saisissez pas à la
main le SMIC de décembre 2026.

## Passage d'année

À la rentrée, dans cet ordre (les écrans sont ceux de Paramètres › Administration, réservés aux
administrateurs, sauf le passage de classe, ouvert aux enseignants) :

1. **Années scolaires › Nouvelle année** : les dates sont proposées (le lendemain de la dernière
   année). La case « Reprendre les classes et la correspondance de <année précédente> » est cochée
   par défaut : les classes de la nouvelle année sont créées avec leur nom, leur niveau et leur
   correspondance de groupes de l'annuaire, et les classes de 1re année nomment la classe de 2e année
   comme classe suivante quand il n'y en a qu'une. L'encart « Préparer l'année » liste ce qu'il reste :
   année courante, classes, groupes de l'annuaire sans classe, classe suivante des classes de 1re
   année, un enseignant par classe.
2. **Classes** (`/teacher/admin/classes`) : vérifiez la **classe suivante** de chaque classe de 1re
   année, ajoutez les enseignants des classes, et corrigez la correspondance si un groupe de
   l'annuaire a changé de nom (`/teacher/admin/directory`).
3. **Rendre courante** la nouvelle année (deux clics ; la toute première année créée l'est d'office) :
   l'ancienne rejoint « Années précédentes », en lecture seule.
4. **Passage de classe** (Classes › Passage de classe, par les enseignants) : les étudiants de 1re
   année passent dans la classe suivante, les autres redoublent, restent à placer ou sortent de la
   filière. Les nouveaux étudiants sont placés à leur première connexion par leur groupe de
   l'annuaire.
5. **Les dossiers** ne sont ni copiés ni déplacés : un dossier est à l'étudiant, pas à sa classe, et le
   suit dans sa nouvelle classe. Les dossiers de l'année passée restent lisibles en « Années
   précédentes ». Les nouveaux étudiants reçoivent leurs dossiers par une distribution de leurs
   enseignants (aide « Distribuer un dossier »). Rien ne supprime un dossier, un compte ou une
   inscription tout seul.
6. Les millésimes réglementaires de la nouvelle année (« Les millésimes réglementaires », ci-dessus),
   puis un `./deploy-prod.sh` si le dépôt en a reçu de nouveaux.

Avant de commencer, faites une sauvegarde de la base (« Sauvegarde ») : le passage de classe se défait
élève par élève, pas en bloc.

## Le journal des versions

`config/changelog.yaml` raconte chaque livraison ; l'écran `/changelog` (menu de l'avatar › Journal
des versions, lisible sans connexion) et la page « À propos » le lisent. Il part avec le code : rien à
lancer sur le serveur. À chaque livraison, **avant** de fusionner `staging` dans `main`, ajoutez une
entrée en tête du fichier :

```yaml
releases:
    - version: '2026.12.01'        # le jour de la livraison ; 2026.12.01.2 pour une seconde le même jour
      date: '2026-12-01'
      summary: 'Deux phrases pour les enseignants.'
      entries:
        - type: nouveaute          # nouveaute, modification, fix, interne (replié à l'écran), autre
          title: 'Ce qui change'
          detail: 'Une phrase de précision.'
```

La version est la date : un test (`ChangelogTest`) refuse une entrée dont le numéro n'est pas sa date,
et une entrée mal formée est ignorée par l'écran plutôt que de le casser. La première entrée du dépôt
porte la date où la construction a été déclarée prête : remplacez-la par le jour de la première
livraison. « À propos » affiche, lui, le commit déployé (`PEYRA_VERSION`, posée par `deploy-prod.sh`).

## Retour en arrière

Le code revient en arrière par git, la base par sa sauvegarde :

1. Si la version fautive a joué des migrations, restaurer la sauvegarde prise juste avant
   (« Restauration ») ; les migrations de Peyra ne sont pas rejouées à l'envers automatiquement.
2. Revenir sur le commit précédent sans attendre un correctif de `main` :

   ```console
   git checkout <commit-précédent>
   export PUBLIC_URL=https://pgi.beaupeyrat.org HTTP_PORT=8080 PEYRA_VERSION=$(git rev-parse --short HEAD)
   docker compose -f compose.yaml -f compose.prod.yaml build --pull
   docker compose -f compose.yaml -f compose.prod.yaml up --wait --remove-orphans
   ```

3. Corriger sur `main` (par une pull request, comme toute livraison). Le prochain
   `./deploy-prod.sh` remet le clone sur `origin/main`.

## Tâches planifiées

Le service `worker` (même image que `php`, `messenger:consume scheduler_default`) lance les tâches de
`App\Scheduler\PeyraSchedule`. Il n'y a pas de crontab sur la machine, et aucune tâche ne supprime
un dossier, un compte ou une inscription.

| Commande | Quand | Ce qu'elle fait |
|---|---|---|
| `app:restore-points:advance` | chaque minute | termine les points de restauration encore en préparation et les retours à un point en cours qu'une requête a laissés (un worker redémarré) |
| `app:mission:advance` | chaque minute | lance la préparation des dossiers dont la mission commence après leur date (mois précédents rejoués), dans un processus à part et de faible priorité (`app:mission:prepare`) ; un dossier préparé l'est en entier ou n'a pas changé ; un échec est dit à l'enseignant, qui le relance |
| `app:distribution:advance` | chaque minute | fait les dossiers d'une distribution laissés en attente, un par passage, puis sert les pièces envoyées à une classe encore en attente |
| `app:fec-import:advance` | chaque minute | reprend les passes d'un import de FEC qu'une requête a laissées ; un import dont une passe échoue s'arrête, il n'est jamais relancé tout seul |
| `app:sage-deposits:advance` | chaque minute | fabrique les dépôts Sage laissés en attente (la copie de l'étudiant recopiée en lecture seule, les écritures de l'export validées) ; un dépôt qui échoue le dit sur sa ligne, il n'est jamais relancé tout seul ; un dépôt remplacé par le suivant perd son dossier, sa ligne et son fichier restent |
| `app:dossier-build:advance` | chaque minute | installe les morceaux des constructions « Avec Claude » qu'une requête a laissés, un à la fois, après un point d'étape ; un morceau qui échoue ramène le modèle à ce point et le dit, il n'est jamais relancé tout seul |
| `app:take-away:advance` | chaque minute | lance la préparation des archives « Emporter le dossier » demandées, dans un processus à part et de faible priorité (`app:take-away:prepare`), et rend la main aussitôt : les autres tâches n'attendent pas |
| `app:exam:settle` | chaque minute | écrit la fin des candidats d'une épreuve dont le temps est écoulé et qu'aucune page n'a encore écrite (journal de l'épreuve, mission rendue, piste d'audit) ; le dossier est figé à l'échéance qu'elle passe ou non |
| `app:connector:purge` | chaque jour à 4 h 17 | supprime les codes et jetons du connecteur Claude expirés depuis plus de 30 jours, et les clients enregistrés que personne n'a jamais autorisés ; garde chaque connexion (« Connexions à Claude »), ne touche à aucun dossier |
| `app:storage:sweep` | chaque jour à 4 h 47 | supprime du stockage les fichiers de plus de 30 jours rangés sous le numéro d'un dossier qui n'existe pas (une copie coupée net, un envoi arrivé pendant une suppression), 500 au plus par passage, et les nomme par numéro de dossier ; jamais un fichier d'un dossier qui existe ou en train de se créer, ni rien hors de `dossiers/`. Si la base ne connaît aucun fichier de ce stockage, rien n'est supprimé et l'erreur est journalisée. `--dry-run` dit ce qui partirait |

Elles ne trouvent presque toujours rien à faire : ce sont des filets, pas le travail courant (les
écrans font le leur dans la requête). Ce qu'il faut savoir :

- **Les voir** : `dc exec php bin/console debug:scheduler` (la liste et la prochaine exécution), et
  `dc logs --tail=50 worker` : une ligne par exécution, « Scheduled task "…" exited with code 0 »
  suivie de la sortie de la commande. Une tâche qui sort avec un code autre que 0 est journalisée au
  niveau erreur, avec sa sortie.
- **Le worker redémarre toutes les heures** (`--time-limit=3600`, `restart: unless-stopped`) : c'est
  voulu, il repart seul. Une tâche tombée pendant qu'il était arrêté est jouée une fois à son retour
  (`processOnlyLastMissedRun`). `dc ps` doit montrer `worker` « Up » ; sinon `dc up -d worker`.
- **Un verrou par ressource** (dossier, distribution) sur le volume `app_locks`, partagé par `php` et
  `worker` : une commande lancée à la main et la tâche planifiée ne travaillent jamais en même temps
  sur la même chose. On peut donc lancer à la main, sans risque, `dc exec php bin/console
  app:distribution:advance` pour finir tout de suite ce qui attend.
- **Les archives « Emporter le dossier »** se préparent une à une dans le conteneur `worker`, 160 Mo de
  mémoire au plus fort. Une préparation arrêtée (redémarrage du worker) reprend où elle en était. Les
  pages déjà imprimées sont gardées dans son `/tmp` (400 Mo au plus), les archives finies dans le
  stockage des documents, sous `archives/` ; elles partent avec leur dossier.
- **En développement**, le worker est facultatif : `docker compose --profile worker up -d worker`.
- **Pas d'autre tâche** : la sauvegarde, le renouvellement des certificats et la surveillance ne sont
  pas des tâches de Peyra (« Sauvegarde », « Supervision et alertes »).

Ajouter une tâche est une décision : `PeyraScheduleTest` fixe la liste.

## Vérifier que tout va bien

Après un déploiement, et chaque fois qu'on doute (les commandes `dc` : « Diagnostics ») :

| Commande | Réponse attendue |
|---|---|
| `curl -fsS http://127.0.0.1:8080/health` (sur la machine) et `https://pgi.beaupeyrat.org/health` | `{"status":"ok"}` : PHP répond, la base n'est pas sollicitée |
| `dc ps` | `php` « healthy », `worker` et `gotenberg` « Up » |
| `dc exec php bin/console doctrine:migrations:status` | « Already at latest version », `New 0` : la base est à jour et joignable |
| `dc exec php bin/console app:ldap:check [identifiant]` | « L'annuaire répond et le compte de service se lie » ; avec un identifiant, comment la personne est lue et ce que la règle d'entrée en fait |
| `dc exec php bin/console app:pdf:check` | « Gotenberg répond et produit un PDF » : fabrique un document d'une page, le relit, ne garde rien |
| `dc exec php bin/console app:storage:check` | « Le stockage écrit, lit, liste et supprime » : un fichier à elle sous `healthcheck/`, effacé aussitôt ; aucune clé n'est affichée. Sur S3, c'est la preuve que la clé et la politique tiennent |
| `dc exec php bin/console app:regulatory:sync --dry-run` | rien à installer (les valeurs « conservées » sont celles d'un administrateur) |
| `dc logs --tail=50 worker` | une ligne « exited with code 0 » par tâche et par minute |

Les trois commandes `app:…:check` sortent avec un code autre que 0 quand elles échouent et disent
quoi regarder ensuite : un script de supervision peut s'en servir tel quel.

## Sauvegarde

Quatre choses à sauvegarder, à la fréquence où vous accepteriez de les perdre. Au minimum : la base
**chaque nuit** et **avant toute mise à jour qui porte des migrations** (on ne revient pas en arrière
sur une migration jouée). Peyra ne sauvegarde rien lui-même ; la planification (cron ou tâche de la
machine) est celle de l'établissement.

- **La base**, avec l'utilisateur de Peyra (`user_pgi`), qui a tous les droits sur sa base. Le client
  MariaDB n'est pas dans l'image de Peyra : l'image officielle le fournit sans rien installer, et le mot
  de passe passe par l'environnement plutôt que par la ligne de commande :

  ```console
  docker run --rm -e MYSQL_PWD='<mot de passe>' mariadb:11.8 \
    mariadb-dump --single-transaction --routines --triggers -h <serveur> -u user_pgi pgi_mngmt \
    | gzip > pgi_mngmt-$(date +%F).sql.gz
  ```

  `--single-transaction` donne une image cohérente sans bloquer les écrans. Le fichier contient les
  noms des étudiants et leurs dossiers : gardez-le chiffré et hors de la machine. Contrôle rapide :
  `gunzip -c pgi_mngmt-AAAA-MM-JJ.sql.gz | grep -c '^CREATE TABLE'` donne le nombre de tables (82 le
  29/11/2026) ; une sauvegarde qui n'a jamais été restaurée n'est pas une sauvegarde (« Restauration »).
- **Les fichiers des dossiers** : sur S3 (`PEYRA_STORAGE=s3`), le compartiment créé par Terraform
  est versionné : un fichier supprimé ou remplacé reste récupérable 90 jours (« Le compartiment S3
  (Terraform) »). Cela protège d'une erreur, pas de la perte du compte AWS : pour une copie hors AWS,
  `aws s3 sync` depuis la machine d'un exploitant qui a un profil de lecture. En `local`, ils sont dans
  le volume `app_storage`, à copier avec la base :

  ```console
  docker run --rm -v peyra_app_storage:/d:ro -v "$PWD":/out debian:13-slim tar czf /out/peyra-fichiers-$(date +%F).tgz -C /d .
  ```

  (le nom du volume est préfixé par celui du projet Compose : `docker volume ls`). Les autres
  volumes ne tiennent que les sessions (`php_sessions`), les verrous (`app_locks`) et l'état de
  Caddy : rien à sauvegarder.
- **Les fichiers du serveur** (`.env.prod.local`, `deploy-prod.sh`, `certs/`), et l'état Terraform
  (`infra/terraform/terraform.tfstate`, sur la machine d'où vous l'avez lancé) : une copie hors de la
  machine, chiffrée. Sans `.env.prod.local`, il faudrait retrouver chaque secret : les clés Mercure se
  régénèrent, mais le mot de passe du compte de service de l'annuaire et la clé S3 se redemandent à
  leurs propriétaires.
- **Le code** est dans git : rien à sauvegarder.

## Restauration

La base est restaurée **par-dessus** l'existante : le fichier de la sauvegarde supprime et recrée chaque
table (`DROP TABLE IF EXISTS`), il n'y a donc pas de base à vider avant. Les migrations ne sont pas
rejouées : la sauvegarde porte déjà son état (`doctrine_migration_versions`).

1. Arrêtez l'application, pour qu'aucune écriture ne passe pendant la restauration :
   `dc stop php worker`.
2. Restaurez :

   ```console
   gunzip -c pgi_mngmt-AAAA-MM-JJ.sql.gz | docker run --rm -i -e MYSQL_PWD='<mot de passe>' mariadb:11.8 \
     mariadb -h <serveur> -u user_pgi pgi_mngmt
   ```

3. Si la sauvegarde est antérieure à la version déployée, remettez le code au commit qui lui
   correspond (« Retour en arrière »), ou laissez `./deploy-prod.sh` rejouer les migrations qui
   manquent à la base restaurée : au redémarrage, `php` joue les migrations nouvelles avant d'écouter.
4. Redémarrez (`./deploy-prod.sh`, ou `dc up -d` si le code n'a pas changé), puis « Vérifier que tout va
   bien » : `migrations:status` doit montrer la base à jour, et un dossier doit s'ouvrir.
5. **Les fichiers** vont avec la base. Une base restaurée à une date et un compartiment plus récent ne
   se contredisent pas (les fichiers de plus sont des orphelins inoffensifs) ; l'inverse, des
   fichiers perdus qu'une ligne de la base nomme encore, se rattrape par les versions du compartiment
   (console AWS, « Afficher les versions ») ou par la copie du volume `app_storage` :
   `docker run --rm -v peyra_app_storage:/d -v "$PWD":/in debian:13-slim tar xzf /in/peyra-fichiers-AAAA-MM-JJ.tgz -C /d`.

**Essayer une restauration sans toucher à la production** : sur une machine à part, une pile de
développement ou une base MariaDB 11.8 jetable (`docker run -d -e MARIADB_ROOT_PASSWORD=… mariadb:11.8`)
reçoit le même fichier ; avec `DATABASE_URL` pointée vers elle, `bin/console doctrine:migrations:status`
doit répondre « Already at latest version ». C'est ce que le dossier de développement a fait pour ce
guide : sauvegarde (82 tables), restauration par-dessus la base, mêmes tables, mêmes lignes
(59 migrations, 35 dossiers), `migrations:status` à jour.

## Changer un secret

Compose lit `.env.prod.local` à la **création** des conteneurs : après chaque modification, recréez
`php` et `worker` (`./deploy-prod.sh`, ou, sans reconstruire l'image, `dc up -d --force-recreate php
worker`), puis « Vérifier que tout va bien ». Faites passer un secret par un canal sûr (une session SSH),
jamais par courriel ni messagerie, et ne le copiez jamais dans git.

| Secret | Quand | Comment | Effet |
|---|---|---|---|
| `APP_SECRET` | sur soupçon de fuite, ou par hygiène | `openssl rand -hex 32` dans `.env.prod.local`, recréer | Aucun visible : les sessions sont des fichiers du volume `php_sessions` et leur identifiant est aléatoire, personne n'est déconnecté (vérifié : une session ouverte reste valable avec un autre `APP_SECRET`). La valeur ne signe que les adresses signées de Symfony, que Peyra n'utilise pas |
| `MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_SUBSCRIBER_JWT_KEY` | idem | `openssl rand -hex 32` chacune, deux valeurs différentes ; recréer `php` **et** `worker` (le hub est dans `php`, le worker publie) | Le suivi en direct est coupé le temps du redémarrage : les pages de suivi ouvertes se rouvrent d'un rechargement |
| mot de passe de `DATABASE_URL` | départ d'un administrateur, fuite | changer le mot de passe de `user_pgi` sur le serveur MariaDB (`ALTER USER`), puis la valeur dans `DATABASE_URL` (en encodant `@ : / # ? %`), recréer | Court arrêt le temps du redémarrage ; entre les deux gestes, l'application ne se connecte plus : enchaînez-les |
| `LDAP_SEARCH_PASSWORD` | le compte de service est renouvelé côté annuaire | le même que celui de Formatool s'il le partage : changez-le d'abord côté annuaire, puis ici, recréer, `app:ldap:check` | Personne ne peut se connecter entre les deux gestes (les sessions ouvertes continuent) ; Peyra ne garde aucun mot de passe d'étudiant |
| `certs/ldap-ca.pem` | le certificat de l'annuaire est renouvelé | remplacer le fichier, recréer, `app:ldap:check` | idem |
| `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` | clé exposée, ou par hygiène | `terraform plan -replace=aws_iam_access_key.storage` puis `apply` (« Le compartiment S3 »), recopier les deux valeurs, recréer, `app:storage:check` | L'ancienne clé cesse de fonctionner dès l'`apply` : le dépôt et la lecture de fichiers échouent jusqu'à la recréation |
| `PEYRA_ADMIN_LOGINS` | arrivée ou départ d'un administrateur | liste d'identifiants séparés par des virgules ; les autres administrateurs se désignent dans Paramètres › Administration | Pris au démarrage |

`TRUSTED_PROXIES`, `PUBLIC_URL` et les adresses (`FORMATOOL_URL`) ne sont pas des secrets mais se changent
de la même façon.

## Supervision et alertes

Ce que Peyra fournit :

- `/health` répond 200 tant que PHP sert des requêtes, **sans toucher à la base** : il distingue
  « l'application est debout » de « sa base est tombée ». La sonde de Docker (`php` « healthy ») interroge
  Caddy, pas l'application : `dc ps` ne prouve pas que les pages s'affichent.
- Les journaux de `php` et de `worker` vont sur la sortie d'erreur en JSON, bornés à 5 × 10 Mo par
  service (3 × 10 Mo pour `gotenberg`) : `dc logs --tail=200 php`. En production, une erreur est
  journalisée avec les messages qui l'ont précédée ; les 404 et 405 ne le sont pas.
- Chaque tâche planifiée écrit une ligne par exécution (« Tâches planifiées »).
- Les trois contrôles `app:ldap:check`, `app:pdf:check` et `app:storage:check` (code de sortie non nul
  en cas d'échec).
- Dans l'application, pour un administrateur : Paramètres › Administration › Journal des connexions et
  Journal d'administration.

**Ce que Peyra n'a pas** : aucune alerte n'est envoyée (ni courriel, ni Discord, ni autre : Peyra n'envoie
aucun courriel), aucune sauvegarde ni aucun renouvellement de certificat. Quelqu'un doit regarder. Le
plus simple, à la charge de l'établissement :

- une sonde extérieure (celle qui surveille déjà Formatool, ou un `curl -fsS https://pgi.beaupeyrat.org/health`
  toutes les cinq minutes) : un site qui ne répond pas, ou nginx qui rend 502, se voit de l'extérieur
  seulement ;
- une tâche de la machine qui lance chaque nuit les trois `app:…:check` et `doctrine:migrations:status`
  et prévient si l'un sort en erreur ;
- le journal du worker relu après chaque mise à jour.

Cet écart est connu : le brancher sur l'alerte de l'établissement est une décision de l'exploitant, pas
une fonction de Peyra.

## En cas de panne

Dans l'ordre : `dc ps`, `dc logs --tail=200 php`, puis les contrôles de « Vérifier que tout va bien ».
Le tableau de « Diagnostics » donne la cause d'après le symptôme ; voici ce qu'on fait ensuite.

| Panne | Ce que les gens voient | Ce qu'on fait |
|---|---|---|
| **Peyra ne répond pas du tout** (502 de nginx) | une page d'erreur de nginx | `curl http://127.0.0.1:8080/health` sur la machine : si rien, `dc ps` puis `dc up -d` (ou `./deploy-prod.sh`) ; si ça répond, c'est nginx, le port 8080 ou le pare-feu |
| **La base est injoignable** | « L'opération n'a pas abouti » sur chaque écran ; `/health` répond encore | le serveur MariaDB (partagé avec Formatool : la panne se voit aussi chez lui), le réseau, `DATABASE_URL` ; `php` redémarre tout seul au retour de la base. Une base corrompue : « Restauration » |
| **L'annuaire est injoignable** | personne ne peut ouvrir de session ; les sessions ouvertes continuent | `app:ldap:check` ; le certificat (`certs/ldap-ca.pem`), le compte de service, l'annuaire lui-même |
| **Gotenberg est tombé** | « Le document n'a pas pu être produit » sur les éditions et les PDF ; la saisie n'est pas touchée | `app:pdf:check`, `dc restart gotenberg` ; rien n'est perdu, on relance l'édition |
| **Le stockage répond mal** | les envois de pièces échouent avec une phrase ; la saisie comptable n'est pas touchée | `app:storage:check` : `AccessDenied` = clé ou politique, `NoSuchBucket` = nom ou région ; `terraform plan` doit répondre `No changes.` |
| **Mercure ne diffuse plus** | le suivi de la classe ne se met plus à jour tout seul ; recharger la page le met à jour | les clés Mercure, `PUBLIC_URL`, la `location /.well-known/mercure` de nginx |
| **Le worker est arrêté** | rien de visible tout de suite ; un point de restauration, une distribution ou un import de FEC laissé en route reste en attente | `dc ps`, `dc logs worker`, `dc up -d worker` ; ou lancer à la main la commande `…:advance` concernée |
| **Une mise à jour casse quelque chose** | selon le défaut | « Retour en arrière » : le code revient par git, la base par sa sauvegarde si des migrations ont été jouées |
| **Une donnée a été effacée par erreur** | un dossier ou une écriture manque | les points de restauration du dossier (aide « Points de restauration ») pour un dossier ; la sauvegarde de la base et les versions du compartiment pour le reste |
| **Disque plein sur la machine** | des conteneurs qui ne démarrent plus | `docker system df`, `docker image prune -f` (le script le fait à chaque déploiement) ; les journaux sont bornés, les volumes ne grossissent que par `app_storage` en stockage local |

Après toute panne : « Vérifier que tout va bien », puis un `dc logs --tail=100 worker` : le worker
reprend ce que la panne avait laissé en route.

## Sauvegarde du dépôt et de ce guide

Ce guide, `infra/terraform/` et `compose.prod.yaml` sont dans le dépôt ; les fichiers de la machine
(`deploy-prod.sh`, `.env.prod.local`, `certs/`) n'y sont pas : leur modèle est dans « Les fichiers du
serveur ». Un changement du script sur le serveur se reporte à la main dans ce document.

## Diagnostics

Compose substitue `PUBLIC_URL` dans `compose.prod.yaml` pour **toute** commande, même `logs` ou
`exec`, et refuse sans elle. À la main, commencez donc par :

```console
cd /srv/peyra
export PUBLIC_URL=https://pgi.beaupeyrat.org HTTP_PORT=8080 PEYRA_VERSION=$(git rev-parse --short HEAD)
alias dc='docker compose -f compose.yaml -f compose.prod.yaml'
```

| Question | Où regarder |
|---|---|
| Le conteneur répond-il ? | `curl -fsS http://127.0.0.1:8080/health` sur la machine de Peyra (200, sans base) ; de l'extérieur, `https://pgi.beaupeyrat.org/health` |
| Que fait la pile ? | `dc ps`, puis `dc logs --tail=200 php` (ou `worker`, `gotenberg`) ; les journaux sont bornés à 5 × 10 Mo par service |
| Les migrations sont-elles passées ? | les journaux de `php` au démarrage (« Successfully migrated ») ; `dc exec php bin/console doctrine:migrations:status` |
| Personne ne peut se connecter | `dc exec php bin/console app:ldap:check` (annuaire, compte de service, base de recherche, certificat), puis avec un identifiant |
| Une personne est refusée | `dc exec php bin/console app:ldap:check <identifiant>` : ses groupes et la règle d'entrée ; Paramètres › Administration › Journal des connexions |
| Le journal des connexions montre l'adresse de nginx, ou une adresse en `172.…` | `TRUSTED_PROXIES` ne contient pas l'adresse que Peyra voit. Docker la remplace par celle de son pont quand nginx arrive en IPv6 (proxy de Docker) : mettez l'adresse affichée, ou `REMOTE_ADDR` si le pare-feu ferme le port à tout autre |
| Les liens ou les redirections partent en `http://` | `TRUSTED_PROXIES` (ci-dessus) et l'en-tête `X-Forwarded-Proto` du bloc nginx |
| Le suivi en direct ne bouge pas | la `location /.well-known/mercure` de nginx (`proxy_buffering off`), les clés Mercure, `PUBLIC_URL` |
| Un document PDF ne sort pas (« Le document n'a pas pu être produit ») | `dc exec php bin/console app:pdf:check`, puis `dc logs --tail=100 gotenberg` et `dc logs php` (ligne « Gotenberg failed on … ») ; `dc restart gotenberg` |
| Un envoi de fichier échoue | `dc exec php bin/console app:storage:check` ; `PEYRA_STORAGE` et les `S3_*` (les sorties de Terraform) ; les journaux de `php` : `AccessDenied` = clé ou politique (`terraform plan` doit dire `No changes.`), `NoSuchBucket` = nom ou région ; au-delà de 64 Mo, c'est nginx qui refuse (413) |
| Une tâche planifiée échoue | `dc logs worker` : une ligne par exécution (« Scheduled task … exited with code … »), la fin de sa sortie quand elle échoue ; `dc exec php bin/console debug:scheduler` |
| Une valeur réglementaire manque ou paraît fausse | `dc exec php bin/console app:regulatory:sync --dry-run` (ce qui reste à installer, les valeurs « conservées » d'un administrateur) ; Paramètres › Paramètres réglementaires, la fiche de la valeur et son historique |
| « À propos » affiche une autre version | `PEYRA_VERSION` est exportée par `deploy-prod.sh` : un déploiement à la main doit l'exporter aussi |

## Essai local de la pile de production

La pile de production se monte sur une machine de développement, à côté de celle de dev, sous un
autre nom de projet et un autre port, contre une base MariaDB 11.8 jetable et l'annuaire fictif
(un fichier Compose de plus, hors du dépôt, qui ajoute `database` et `openldap`), avec un
`.env.prod.local` fictif à retirer après :

```console
export PUBLIC_URL=https://pgi.example.org HTTP_PORT=8280 PEYRA_VERSION=essai
docker compose -p peyra-prodtest -f compose.yaml -f compose.prod.yaml -f /tmp/…/essai.yaml up --wait
curl -fsS http://127.0.0.1:8280/health
docker compose -p peyra-prodtest down -v      # cette pile-là seulement
```
