# Docker

## L'essentiel

Ce projet lance deux conteneurs, et deux autres le temps d'un contrôle :

| Conteneur | Rôle | Adresse sur votre machine |
|---|---|---|
| `app` | L'API : PHP et le serveur web FrankenPHP, en développement | <http://localhost:8080> |
| `database` | PostgreSQL : les comptes, le catalogue, les favoris et les refresh tokens | Un port choisi par Docker |
| `…-prod` | La même image, en production, lancée et supprimée par [verifier-api.sh](../tests/verifier-api.sh) | <http://localhost:8081>, pendant le contrôle |
| `…-refus` | La même image, en production avec la phrase de passe de développement : elle doit refuser de démarrer | Aucune |

Les termes (image, conteneur, service, montage, volume) sont expliqués dans [le document de Junior-Nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/docker.md).

## Ce qui a changé depuis Junior-Nv5

| Fichier | Changement | Pourquoi |
|---|---|---|
| [Dockerfile](../Dockerfile) | Image de base épinglée par son digest | L'image publiée sur GHCR doit être construite sur la même base que celle des contrôles |
| [Dockerfile](../Dockerfile) | Un utilisateur sans privilège, `app` | L'image est publiée : elle ne tourne plus en `root`, voir [plus bas](#un-utilisateur-sans-privilège) |
| [Dockerfile](../Dockerfile) | Une entrée, [docker/entrypoint.sh](../docker/entrypoint.sh) | Contrôler les secrets et créer les clés JWT avant le serveur, voir [plus bas](#lentrée-du-conteneur) |
| [compose.yaml](../compose.yaml) | `JWT_PASSPHRASE` au lieu de `API_WRITE_TOKEN` | La phrase de passe des clés JWT, voir [plus bas](#la-phrase-de-passe-des-clés-jwt) |
| [compose.override.yaml](../compose.override.yaml) | `user: root` pour le service `app` | Le montage du projet, en développement seulement |
| [.dockerignore](../.dockerignore) | `config/jwt/*.pem`, `public/bundles` et les copies `* 2*` | Aucune clé dans l'image ; pas de fichiers d'iCloud |

## L'ordre de démarrage

```bash
docker compose up -d --build --wait database app
docker compose exec app php bin/console doctrine:migrations:migrate
docker compose exec app php bin/console doctrine:fixtures:load
```

Aucune variable à donner : la phrase de passe des clés JWT a une valeur de développement dans [.env](../.env). `fixtures:load` **vide toutes les tables** avant de les remplir. Les fois suivantes, `docker compose up -d --wait` suffit.

## Usage

```bash
docker compose ps
docker compose logs app
docker compose exec app ls -l config/jwt
docker compose exec database psql -U app -d app
docker compose down
docker compose down -v
```

Dans l'ordre : voir les conteneurs, lire le journal de l'API, voir les clés JWT, ouvrir `psql` dans la base, tout arrêter, tout arrêter en supprimant aussi le volume, **base de données comprise**.

## L'image

```dockerfile
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb
RUN install-php-extensions @composer intl zip pdo_pgsql pcov
ENV SERVER_NAME=:80
```

- **Le digest** (`@sha256:…`) désigne une image précise, octet pour octet. Une étiquette comme `1.14.3-php8.5.14-trixie` peut être repoussée par l'éditeur, par exemple pour une mise à jour de Debian. Avec l'étiquette, le job `publish` de la CI aurait pu construire sur une autre base que le job `docker`, qui fait les contrôles. Le commentaire garde l'étiquette lisible, et [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) y lit les versions de FrankenPHP et de PHP.
- **`pdo_pgsql`** parle à PostgreSQL, **`pcov`** mesure la couverture des tests, `intl` et `zip` servent à Symfony et à Composer.
- **`SERVER_NAME=:80`** : HTTP simple, pour n'importe quel nom de domaine.

`composer install` tourne dans l'image : elle contient le code et ses dépendances, outils de développement compris. Le service `app` tourne en développement : `APP_ENV=dev` vient de [.env](../.env).

### Un utilisateur sans privilège

```dockerfile
RUN useradd --create-home "$USER" \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R "$USER:$USER" /config/caddy /data/caddy \
    && install -d -o "$USER" -g "$USER" /app
COPY --chown=$USER:$USER . /app
USER $USER
```

C'est la méthode de la documentation de FrankenPHP (« Running as a Non-Root User ») :

- `useradd` crée l'utilisateur `app` (uid 1000) ;
- `setcap` donne au seul binaire `frankenphp` le droit d'écouter sur le port 80, réservé à `root` sous Linux ;
- `chown` lui donne les dossiers de Caddy, et `install -d` le dossier `/app` lui-même, que `COPY --chown` ne change pas ;
- `USER app` : `composer install`, puis le serveur, tournent sous cet utilisateur.

Si un attaquant prenait la main sur PHP, il n'aurait que les droits de `app`, pas ceux de `root`. Pour le vérifier sur l'image :

```bash
docker run --rm --entrypoint id junior-plus-plus-nv1-app
```

```text
uid=1000(app) gid=1000(app) groups=1000(app)
```

**En développement, le service `app` tourne en `root`**, par [compose.override.yaml](../compose.override.yaml). Votre dossier est monté dans `/app` et appartient à votre utilisateur. Sous Linux, et donc sur les machines de la CI (uid 1001), l'uid 1000 de l'image ne pourrait y créer ni les clés `config/jwt/*.pem` ni le cache de PHPUnit. `root` reste limité à ce conteneur de développement monté ; l'image publiée et le conteneur de production de `verifier-api.sh` tournent sans privilège.

**Conséquence sur un hôte Linux** : les fichiers que ce conteneur crée dans le dossier monté (les clés `config/jwt/*.pem`, le contenu de `var/`) appartiennent à `root` côté hôte, et votre utilisateur ne peut plus les modifier ni les supprimer. Sous macOS avec Docker Desktop, le partage de fichiers masque ce problème. Pour les reprendre :

```bash
sudo chown -R "$(id -u):$(id -g)" config/jwt var
```

## L'entrée du conteneur

[docker/entrypoint.sh](../docker/entrypoint.sh) tourne avant le serveur, à chaque démarrage :

```sh
php docker/verifier-secrets-prod.php
php bin/console lexik:jwt:generate-keypair --skip-if-exists --no-interaction
php docker/verifier-cles-jwt.php
exec docker-php-entrypoint "$@"
```

1. **[verifier-secrets-prod.php](../docker/verifier-secrets-prod.php)** : en production (`APP_ENV=prod`, sans tenir compte de la casse ni des espaces), le conteneur refuse de démarrer si `APP_SECRET` ou `JWT_PASSPHRASE` est vide, ou égal à une valeur écrite dans les fichiers `.env` du dépôt. Ces valeurs sont publiques. Hors production, le script ne vérifie rien.
2. **`lexik:jwt:generate-keypair --skip-if-exists`** crée la paire de clés si elle manque, chiffrée par `JWT_PASSPHRASE`, et garde celle qui existe. Les clés ne sont **jamais dans l'image** : [.dockerignore](../.dockerignore) exclut `config/jwt/*.pem`. En développement, `config/jwt/` est celui de votre dossier, monté ; les clés y restent d'un démarrage à l'autre.
3. **[verifier-cles-jwt.php](../docker/verifier-cles-jwt.php)** exige les deux fichiers, non vides. `lexik:jwt:check-config` répond « OK » même sans eux : il ne suffit pas.
4. `exec docker-php-entrypoint` passe la main à l'entrée d'origine de FrankenPHP.

Le script tourne en `set -eu` : si une étape échoue, le conteneur s'arrête, avec le message de l'étape.

Le contrôle des secrets ne regarde que les valeurs du dépôt : une autre valeur faible, comme `changeme`, passe. Il ne remplace pas un vrai gestionnaire de secrets.

## La phrase de passe des clés JWT

```yaml
    environment:
      JWT_PASSPHRASE: ${JWT_PASSPHRASE:?JWT_PASSPHRASE est vide}
```

`${JWT_PASSPHRASE:?…}` se lit : la valeur de `JWT_PASSPHRASE` dans le terminal qui lance `docker compose`, sinon celle du fichier [.env](../.env), que Docker Compose lit aussi ; si les deux sont vides, `docker compose` s'arrête avec ce message. La valeur de `.env` est une valeur de **développement**, publique ; elle suffit sur votre machine.

Trois conséquences :

- **Une vraie variable passe avant les fichiers `.env`.** Celle de `compose.yaml` l'emporte sur un `.env.local` monté dans `/app`.
- **Des clés créées avec une phrase de passe ne s'ouvrent pas avec une autre.** Si vous changez la phrase, supprimez `config/jwt/*.pem` : le conteneur en crée de nouvelles au démarrage. Tous les JWT déjà émis deviennent invalides.
- **En production, la phrase vient de l'environnement**, jamais de `.env`. L'entrée refuse de démarrer sinon.

## Le contrôle en production

[verifier-api.sh](../tests/verifier-api.sh) lance **la même image** dans deux conteneurs jetables, sans montage : c'est le code copié dans l'image qui tourne.

Le premier reçoit la phrase de passe de développement, avec `APP_ENV=prod`. Il doit s'arrêter seul, en code 1, avec le message `JWT_PASSPHRASE vaut la valeur de développement du dépôt`.

Le second est le vrai contrôle :

| Variable | Valeur | Pourquoi |
|---|---|---|
| `APP_ENV` et `APP_DEBUG` | `prod` et `0` | Le corps des erreurs dépend du mode debug : c'est ce qu'il faut vérifier |
| `APP_SECRET` et `JWT_PASSPHRASE` | Tirés au hasard | Pas les valeurs publiques du dépôt |
| `DATABASE_URL` | Celle du service `app` | La même base, lue sur le conteneur `app` avec `docker inspect` |
| `FRANKENPHP_CONFIG` | `worker ./public/index.php 1` | **Le mode worker**, avec un seul worker |

Avant de le démarrer, le script vérifie que l'image ne contient **aucun fichier `.pem`**. Le conteneur crée donc ses propres clés, sous l'utilisateur `app`. Puis le script joue, avec `curl` : connexion, rafraîchissement, réutilisation refusée, 403, 404, 405, 422, déconnexion, ancien JWT refusé, et le document OpenAPI. Le détail est dans [ci-cd.md](ci-cd.md#le-contrôle-en-production).

## L'image publiée sur GHCR

Après chaque fusion sur `main`, la CI publie l'image sur le registre de GitHub, GHCR :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:dev
```

Elle porte deux étiquettes : `dev`, la dernière, et `sha-<7 caractères>`, le commit dont elle vient. **Jamais `latest`** : par convention, `latest` est ce qu'on déploie, et cette image n'est pas faite pour ça. Son label le dit aussi :

```bash
docker image inspect ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:dev \
  --format '{{index .Config.Labels "org.opencontainers.image.description"}}'
```

```text
Image de formation (dev), pas une image de production
```

C'est la même image que celle de `docker compose`. Elle ne démarre pas seule : il lui faut une base PostgreSQL (`DATABASE_URL`), et, avec `APP_ENV=prod`, un `APP_SECRET` et une `JWT_PASSPHRASE` secrets. Comment elle est construite et envoyée : [ci-cd.md](ci-cd.md#le-job-publish).

## Une image de formation, pas de production

L'image est publiée, mais elle n'est **pas une image de production**. Les raisons, une par une :

- **Elle contient les dépendances de développement** : PHPUnit, PHPStan, MakerBundle, et les fixtures, qui vident la base.
- **Elle contient les fichiers `.env` du dépôt**, avec leurs valeurs publiques : `APP_SECRET` de `.env.dev`, `JWT_PASSPHRASE` de `.env`. L'entrée refuse de démarrer en production avec elles, mais elles sont dans l'image.
- **Le mode par défaut est `dev`**, avec le mode debug.
- **Le mot de passe de la base est public** : `!ChangeMe!` est la valeur de la recette Symfony.
- **Elle répond en HTTP simple**, sans chiffrement : un JWT y circulerait en clair.
- **Elle n'a ni contrôle de santé (`HEALTHCHECK`), ni journaux structurés, ni construction en plusieurs étapes.**

Ce qui la protège sur votre machine : chaque port est publié sur `127.0.0.1` seulement. L'image de production, construite en plusieurs étapes, sans outils de développement, arrive en Junior++Nv5.

## Le montage du projet et les volumes anonymes

```yaml
    volumes:
      - .:/app
      - /app/vendor
      - /app/var
      - caddy_data:/data
      - caddy_config:/config
```

La première ligne rend votre dossier visible dans le conteneur `app` : pas besoin de reconstruire l'image après un changement de code. La deuxième et la troisième gardent le `vendor/` de l'image et donnent au conteneur son propre `var/`. Les deux dernières gardent les données de Caddy.

Un volume anonyme se remplit **une seule fois**, à sa création. Si `composer.lock` change, `-V` recrée ces volumes :

```bash
docker compose up -d --build --wait -V
```

## Le port inutilisé de `.env`

[.env](../.env) donne une adresse de base qui ne mène nulle part, sur le port `65432`. Une commande lancée par habitude sur votre machine, sans la Symfony CLI, échoue au lieu de toucher la base d'un autre projet sur le port `5432`. L'explication complète est dans [le document de Junior-Nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/docker.md#le-port-inutilisé-de-env). Le port publié de la base se lit avec :

```bash
docker compose port database 5432
```

## L'hôte est contrôlé

Le site n'écoute que sur votre machine (`127.0.0.1`). Cela ne suffit pas : votre navigateur est aussi sur votre machine, et il ouvre des pages venues d'ailleurs.

Une page piégée, sur `pirate.example`, peut changer l'adresse de son propre nom pour `127.0.0.1`. Le navigateur croit rester sur `pirate.example`, mais il parle maintenant à votre site, et la page peut lire ses réponses. Cette attaque s'appelle le **DNS rebinding**.

La défense est simple. Le navigateur écrit dans l'en-tête `Host` le nom qu'il croit visiter. Le fichier [.env](../.env) donne la liste des noms acceptés, et Symfony répond par une erreur 400 à tous les autres :

```dotenv
SYMFONY_TRUSTED_HOSTS='^localhost$,^127\.0\.0\.1$'
```

Chaque nom est une expression régulière : `^` marque le début, `$` la fin, et `\.` un vrai point. Sans `^` ni `$`, `localhost.pirate.example` serait accepté. [TrustedHostsTest](../tests/TrustedHostsTest.php) l'essaie.

Pour voir la différence, quand le site tourne :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/api
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8080/api
```

La seconde commande affiche 400. Pour servir le site sous un autre nom, ajoutez ce nom à la variable.

## Pannes fréquentes

| Symptôme | Cause probable | Solution |
|---|---|---|
| `port is already allocated` | Le port 8080 (ou 8081 pour `verifier-api.sh`) est déjà pris | Arrêter l'autre programme |
| Le conteneur `app` s'arrête au démarrage avec `ÉCHEC : démarrage en prod refusé` | `APP_ENV=prod` avec un secret vide ou du dépôt | Passer `APP_SECRET` et `JWT_PASSPHRASE` secrets par l'environnement |
| Toute connexion répond 500, le journal parle de clé ou de phrase de passe | Les clés de `config/jwt/` ont été créées avec une autre `JWT_PASSPHRASE` | Supprimer `config/jwt/*.pem`, puis `docker compose restart app` |
| `JWT_PASSPHRASE est vide` au lancement de `docker compose` | La variable du terminal est vide, et `.env` aussi | Remettre la valeur de `.env`, ou en passer une |
| `verifier-api.sh` : « le service app ne tourne pas » | Le script lance l'image du service `app` | `docker compose up -d --wait` d'abord |
| `database "app_test" does not exist` pendant les tests | La base de test n'est pas créée | Les deux commandes de [base-de-donnees.md](base-de-donnees.md#deux-bases-dans-le-même-postgresql) |
| `Connection refused` sur le port 65432 | `php bin/console` lancé sur votre machine | `symfony console`, ou la commande dans le conteneur |
| `No space left on device` à la construction | Le disque de Docker est plein | Libérer de la place, par exemple le cache de construction, avec les commandes de Docker |
