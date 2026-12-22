# CI/CD

## L'essentiel

L'**intégration continue**, ou CI, vérifie automatiquement chaque changement sur une machine propre. Le **déploiement continu**, ou CD, publie ensuite le résultat. Ce niveau fait les deux à moitié : il publie une **image Docker** sur GHCR, le registre de GitHub, mais ne la déploie nulle part.

**GitHub Actions** exécute le workflow [.github/workflows/ci.yml](../.github/workflows/ci.yml). Il contient trois **jobs** : `quality` et `docker` tournent en parallèle, chacun sur sa machine, à chaque pull request et à chaque push sur `main` ; `publish` ne tourne qu'après un push sur `main`, et seulement si les deux autres ont réussi.

Le déclenchement, le service PostgreSQL et le seuil de couverture sont expliqués dans [le document de Junior-Nv1](https://github.com/baptistedev-fullstack/symfony-junior-nv1/blob/main/docs/ci-cd.md).

Quatre règles valent pour tout le workflow :

- chaque action est **épinglée par son SHA complet**, le commentaire donne la version ;
- `checkout` reçoit `persist-credentials: false` : le jeton de GitHub ne reste pas dans le dossier ;
- les permissions du workflow se limitent à `contents: read` ; seul `publish` reçoit en plus `packages: write` ;
- chaque `run:` tourne en `bash -eo pipefail` (`defaults.run.shell: bash`) : une commande qui échoue au milieu d'un tube fait échouer l'étape. Aucune étape ne masque un échec.

## Ce qui a changé depuis Junior-Nv5

| Job | Changement | Pourquoi |
|---|---|---|
| `quality` | Une étape « Créer les clés JWT », avant la base de test | Les tests émettent et vérifient de vrais JWT ; les clés ne sont jamais dans le dépôt |
| `quality` | `lint:yaml config` seul | Plus de contrat `docs/openapi.yaml` écrit à la main : API Platform le génère |
| `quality` | PHPStan analyse aussi `tests/` et `docker/` | Les scripts PHP de l'entrée du conteneur sont du code comme les autres |
| `docker` | Aucune variable : `JWT_PASSPHRASE` vient de `.env` | Plus de jeton d'écriture à fournir |
| `docker` | `verifier-api.sh` contrôle les jetons, l'utilisateur sans privilège et le refus des secrets de développement | Voir [plus bas](#le-contrôle-en-production) |
| `publish` | Nouveau | La publication de l'image arrive au palier Junior++ |

## Le job `quality`

Il vérifie le code directement sur un **runner**, la machine temporaire prêtée par GitHub.

| Étape | Ce qu'elle fait | Si elle échoue |
|---|---|---|
| Installer PHP | PHP 8.5, `intl`, `pdo_pgsql`, Composer et `pcov` | Version ou extension indisponible |
| Repérer, puis restaurer le cache Composer | Réutilise les paquets déjà téléchargés | Composer n'est pas utilisable |
| Valider composer.json | `composer validate --strict` | Fichier invalide, ou `composer.lock` pas à jour |
| Installer les dépendances | `composer install` | Paquet introuvable |
| Linter la configuration YAML | `lint:yaml config` | Erreur de syntaxe dans `config/` |
| Linter le conteneur | `lint:container` | Une valeur injectée n'a pas le bon type |
| Vérifier le style du code | PHP-CS-Fixer, sans rien modifier | Un fichier est mal mis en forme |
| Chauffer le cache | `cache:warmup` : PHPStan lit le conteneur compilé | La configuration est invalide |
| Analyser le code avec PHPStan | Niveau 8, `src/`, `tests/` et `docker/`, avec 512 Mo | Une erreur de type, sans lancer le code |
| Créer les clés JWT | `lexik:jwt:generate-keypair`, avec la phrase de passe de développement de `.env` | OpenSSL indisponible |
| Créer la base de test | `doctrine:database:create --env=test` | PostgreSQL ne répond pas |
| Appliquer les migrations | `doctrine:migrations:migrate --env=test` | SQL refusé par PostgreSQL |
| Valider le schéma contre PostgreSQL | `doctrine:schema:validate --env=test` | Une entité a changé sans migration |
| Lancer les tests avec la couverture | PHPUnit, avec `pcov` | Un test échoue |
| Vérifier le seuil de couverture | [tests/verifier-couverture.php](../tests/verifier-couverture.php) | Moins de 90 % des lignes de `src/` sont exécutées |
| Auditer les dépendances PHP | `composer audit` | Une faille connue touche un paquet |

Les clés de la CI sont jetables : elles naissent et meurent avec la machine.

La couverture ne compte pas `src/Migrations/` ([phpunit.dist.xml](../phpunit.dist.xml)) : ce code est généré par `make:migration`, et joué par `doctrine:migrations:migrate`, jamais par les tests. Le schéma qu'il produit est vérifié par `doctrine:schema:validate`.

### Les tests de concurrence dans la CI

Trois classes de tests lancent d'**autres processus PHP**, qui doivent attendre un verrou que le test tient : deux rafraîchissements du même refresh token ([RefreshTokenConcurrencyTest](../tests/Api/RefreshTokenConcurrencyTest.php)), une catégorie supprimée pendant l'ajout d'un produit ([CatalogueConcurrencyTest](../tests/Api/CatalogueConcurrencyTest.php)), deux ajouts du même favori ([FavoriteConcurrencyTest](../tests/Api/FavoriteConcurrencyTest.php)). Ces processus reçoivent les variables d'environnement du job, dont `DATABASE_URL` : ils parlent à la même base `app_test`. L'outil commun est [tests/Support/ConcurrentRequest.php](../tests/Support/ConcurrentRequest.php). Aucun test n'est exclu de la CI.

## Le job `docker`

Il vérifie que l'API marche dans les conteneurs décrits par [Dockerfile](../Dockerfile) et [compose.yaml](../compose.yaml), avec le vrai PHP de l'image.

| Étape | Ce qu'elle fait | Si elle échoue |
|---|---|---|
| Démarrer la base et l'API | Construit l'image, attend que les deux services soient prêts ; l'entrée crée les clés JWT | Erreur dans le `Dockerfile`, ou entrée qui refuse de démarrer |
| Appliquer les migrations | Crée les tables dans la base `app` | SQL refusé |
| Vérifier le schéma contre PostgreSQL | `doctrine:schema:validate`, puis `doctrine:migrations:up-to-date` | Une migration manque |
| Charger les fixtures dans PostgreSQL | **Vide toutes les tables**, puis crée 3 comptes, 4 catégories et 12 produits | Une donnée refusée |
| Vérifier l'API contre PostgreSQL | [tests/verifier-postgresql.sh](../tests/verifier-postgresql.sh) | L'API ne fait pas ce qui est attendu |
| Vérifier les jetons et les erreurs de l'API en prod | [tests/verifier-api.sh](../tests/verifier-api.sh) | Voir plus bas |
| Préparer la base de test dans le conteneur | Crée `app_test` et ses tables | La base ne répond pas |
| Lancer les tests dans le conteneur | Les mêmes tests, dans l'image, tests de concurrence compris | Différence entre l'image et le runner |
| Vérifier que les contrôles n'ont pas touché la base de l'application | 3 comptes, 4 catégories, 12 produits, aucun favori ni refresh token | Un script a laissé des données, ou un test a écrit au mauvais endroit |
| Afficher les journaux en cas d'échec | Seulement si une étape a échoué | Sans effet sur le code |
| Arrêter les conteneurs | Toujours, avec les volumes | Sans effet sur le code |

## Le job `publish`

```yaml
  publish:
    if: github.event_name == 'push' && github.ref == 'refs/heads/main'
    needs: [quality, docker]
    permissions:
      contents: read
      packages: write
```

- **`if:`** : seulement après un push sur `main`, donc après la fusion d'une pull request. Une pull request ne publie jamais rien, même venue d'une copie du dépôt.
- **`needs:`** : seulement si `quality` et `docker` ont réussi.
- **`packages: write`** : le droit d'écrire sur GHCR, donné à ce job seul. Le jeton est le `GITHUB_TOKEN` que GitHub crée pour chaque exécution, et qui expire avec elle : aucun secret à créer.

| Étape | Ce qu'elle fait |
|---|---|
| Se connecter à GHCR | `docker login ghcr.io`, le jeton passé par une variable d'environnement et `--password-stdin` : il n'apparaît ni dans la commande ni dans le journal |
| Construire l'image | `docker build` avec deux étiquettes et les labels OCI |
| Envoyer l'image | `docker push` des deux étiquettes |
| Se déconnecter de GHCR | Toujours, même après un échec |

Les deux étiquettes :

| Étiquette | Sens |
|---|---|
| `sha-<7 caractères>` | Le commit dont l'image vient : `sha-1a2b3c4`, par exemple. Elle ne change jamais |
| `dev` | La dernière image publiée. Elle avance à chaque fusion |

**Pas d'étiquette `latest`.** Par convention, `latest` est ce qu'on déploie quand on ne précise rien ; cette image de formation ne doit pas l'être. Les labels OCI disent d'où elle vient : `source` relie le paquet GHCR au dépôt, `revision` donne le commit, `description` (écrit dans le [Dockerfile](../Dockerfile)) dit « Image de formation (dev), pas une image de production ». Sans `title`, `vendor` et `url`, l'image garderait ceux de FrankenPHP.

Les commandes sont des `docker` écrites à la main, et non les actions `docker/login-action` et `docker/build-push-action` : il n'y a aucune action de plus à épingler, et aucune expression `${{ }}` dans un `run:`, où elle pourrait injecter du code.

### Récupérer l'image

Le paquet est public : aucune connexion n'est nécessaire pour le télécharger.

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:dev
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:sha-1a2b3c4
```

La première donne la dernière image, la seconde celle d'un commit précis (remplacez par un SHA réel, visible dans l'onglet **Packages** du dépôt). Ce que contient l'image, et pourquoi elle ne va pas en production : [docker.md](docker.md#limage-publiée-sur-ghcr).

### La limite : une image reconstruite, pas celle qui a été testée

`publish` **reconstruit** l'image au lieu d'envoyer celle que le job `docker` a contrôlée. Les deux viennent du même commit, de la même base épinglée par son digest et du même `composer.lock`, mais ce ne sont pas les mêmes octets : une construction télécharge à nouveau les paquets et refait les couches. La bonne pratique est de construire une fois, de tester cette image-là, puis de la pousser : par exemple, l'envoyer d'abord avec une étiquette temporaire, ou la passer d'un job à l'autre comme artefact. C'est pour un niveau suivant.

## Les deux contrôles de l'API

Ces scripts parlent à l'API avec `curl`, comme un vrai client. PHPUnit ne les lance pas : ils ont besoin de l'API démarrée dans Docker. Ils demandent `curl` 7.71 ou plus et `jq`. Chacun ne fait qu'**une seule connexion, réussie** : le limiteur de connexion n'est jamais atteint, même en les relançant.

### Le contrôle contre PostgreSQL

```bash
bash tests/verifier-postgresql.sh http://localhost:8080
```

| Partie | Ce qui est exigé |
|---|---|
| Connexion | Alice : 200, avec `token`, `refresh_token` et `refresh_token_expiration` du bon type |
| Catalogue et favori | 12 produits ; un favori 201, en base au nom d'alice |
| Rafraîchissement | 200, puis `/api/me` 200 avec le nouveau JWT |
| Dix rafraîchissements simultanés du même refresh token | **Exactement un 200 et neuf 401** ; chacun des neuf refus est en `application/problem+json`, avec le detail `Jeton de rafraîchissement invalide.` |
| Déconnexion | 204, avec le refresh token et le JWT du gagnant ; aucun refresh token du script ne reste en base |
| Schéma | Le mapping et le schéma de PostgreSQL s'accordent |

**La course est probabiliste.** Les dix `curl` partent ensemble, mais rien ne garantit qu'ils arrivent au même instant. Un passage au vert ne prouve donc pas, à lui seul, que deux rafraîchissements simultanés sont départagés. La preuve déterministe est [RefreshTokenConcurrencyTest](../tests/Api/RefreshTokenConcurrencyTest.php), qui tient le verrou lui-même : voir [la fiche 5](formations/05-refresh-token-et-rotation.md#la-course-entre-deux-rafraîchissements). Le script montre que la règle tient aussi sur le vrai serveur. Il a été essayé dans l'autre sens : avec des refresh tokens réutilisables, il reçoit `200 x10` et échoue.

### Le contrôle en production

```bash
bash tests/verifier-api.sh
```

C'est **la preuve du niveau**. Les tests PHPUnit tournent avec un noyau en mode debug, ou un noyau de production sans serveur HTTP ([ProductionErrorsTest](../tests/Api/ProductionErrorsTest.php)). Ici, c'est l'image telle qu'elle est construite, en production, en mode worker, servie par FrankenPHP sur le port 8081 : voir [docker.md](docker.md#le-contrôle-en-production).

| Partie | Ce qui est exigé |
|---|---|
| L'image | Aucun fichier `.pem` dedans |
| Les secrets de développement | Un conteneur de production avec la phrase de passe du dépôt s'arrête seul, en code 1, avec son message |
| Le démarrage | L'utilisateur est `app` ; les deux clés sont créées par le conteneur |
| Le cycle des jetons | Connexion de bob 200, rafraîchissement 200 avec un refresh token différent, `/api/me` 200 |
| La réutilisation | L'ancien refresh token : 401 `Jeton de rafraîchissement invalide.`, avec `WWW-Authenticate: Bearer` |
| Les erreurs | 403 `Accès refusé.`, 404 `Not Found`, 405 avec `Allow: POST`, 422 sur `product` |
| La déconnexion | 204, puis l'ancien JWT : 401 `Jeton d'accès invalide.` |
| La documentation | `/api/docs.jsonopenapi` répond 200 et décrit les trois routes `/api/auth/*` |

Chaque erreur est vérifiée en entier : `application/problem+json`, `status`, un `title`, le `detail` exact, et ni `trace` ni `class`.

Les deux scripts s'arrêtent au premier écart, avec la valeur attendue et la valeur reçue. Ils suppriment ensuite, même après un échec, ce qu'ils ont créé : les favoris et les refresh tokens plus récents que leur démarrage, et les conteneurs jetables.

**Ce qu'ils ne prouvent pas** : que l'API supporte une vraie charge, ni que le limiteur de connexion tient une rafale de tentatives simultanées.

## Lire un échec

1. Sur GitHub, ouvrez l'onglet **Actions**, ou le lien **Details** de la pull request.
2. Ouvrez le job en rouge, puis l'étape en rouge : c'est la première qui a échoué.
3. Lisez la fin de son journal, puis remontez jusqu'à la première erreur.
4. Reproduisez la commande sur votre machine.

| Étape en échec | Commande à relancer en local |
|---|---|
| Valider composer.json | `composer validate --strict` |
| Linter la configuration YAML, le conteneur | `php bin/console lint:yaml config`, `php bin/console lint:container` |
| Vérifier le style du code | `vendor/bin/php-cs-fixer check --diff`, puis `vendor/bin/php-cs-fixer fix` pour corriger |
| Analyser le code avec PHPStan | `php bin/console cache:warmup`, puis `vendor/bin/phpstan analyse --memory-limit=512M` |
| Valider le schéma contre PostgreSQL | `symfony console doctrine:schema:validate` |
| Lancer les tests | `symfony php bin/phpunit`, ou `docker compose exec app php bin/phpunit` |
| Vérifier le seuil de couverture | Les deux commandes de couverture [du README](../README.md#les-contrôles-de-qualité) |
| Auditer les dépendances PHP | `composer audit` |
| Vérifier l'API, ou les jetons en prod | Les deux commandes `bash` ci-dessus, avec l'API démarrée dans Docker |
| Construire ou envoyer l'image (`publish`) | `docker build .` en local ; un refus d'envoi vient souvent des droits du paquet sur GHCR |

Un audit peut échouer sans changement de votre part : une faille vient d'être publiée.
