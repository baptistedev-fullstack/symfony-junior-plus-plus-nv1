# Symfony Junior++ Nv1 : API de catalogue avec API Platform et JWT

Onzième niveau du parcours de formation Symfony, et premier du palier Junior++. Le projet est l'API d'une application mobile de catalogue : des catégories et des produits, lisibles par tous ; des comptes, qui se connectent et gardent leurs produits favoris ; un administrateur, qui gère le catalogue.

Le but n'est pas le catalogue, mais **deux outils qu'on retrouve dans presque toutes les API Symfony** :

- **API Platform 5.1**, qui remplace les contrôleurs écrits à la main du niveau précédent par des ressources déclarées : opérations, droits, filtres, pagination, erreurs et documentation générée ;
- **l'authentification par JWT**, avec LexikJWTAuthenticationBundle, et des refresh tokens qui tournent à chaque usage, avec GesdinetJWTRefreshTokenBundle : connexion, rafraîchissement, réutilisation détectée, déconnexion qui révoque.

C'est aussi le premier niveau qui **publie** quelque chose : une image Docker sur GHCR, après chaque fusion sur `main`.

Ce dépôt se lit : le code d'un côté, la documentation de l'autre. Commencez par [le guide de formation](docs/formations/index.md).

## Prérequis

- Avoir suivi le [niveau précédent](https://github.com/baptistedev-fullstack/symfony-junior-nv5), ou connaître les routes, Doctrine, la validation, la sécurité, le Serializer et les erreurs `problem+json` de Symfony : ils ne sont pas réexpliqués ici.
- Docker avec Docker Compose. C'est tout ce qu'il faut pour la première façon de démarrer.
- `curl`, pour parler à l'API. `jq` rend ses réponses lisibles, et les scripts de contrôle en ont besoin.
- Pour la seconde façon : PHP 8.5.12 ou plus avec les extensions `intl`, `pdo_pgsql` et `openssl`, Composer et la [Symfony CLI](https://symfony.com/download). Docker reste nécessaire pour la base.

## Démarrage avec Docker

```bash
docker compose up -d --build --wait database app
docker compose exec app php bin/console doctrine:migrations:migrate
docker compose exec app php bin/console doctrine:fixtures:load
```

1. Construire l'image, puis démarrer la base et l'API. `--wait` attend qu'elles soient prêtes. Au premier démarrage, le conteneur crée la paire de clés JWT dans `config/jwt/`, chiffrée par la phrase de passe de développement de [.env](.env).
2. Créer les tables : les comptes, le catalogue, les favoris et les refresh tokens.
3. Charger les données de démonstration. **Cette commande vide d'abord toutes les tables.**

Les commandes 2 et 3 demandent une confirmation : répondez `yes`.

L'API répond sur <http://localhost:8080/api/products>, et sa documentation sur <http://localhost:8080/api/docs>. Cette adresse n'est accessible que depuis votre machine. Un parcours `curl` complet, de la connexion à la déconnexion, est dans [docs/api.md](docs/api.md).

Les tests utilisent une base à part, `app_test`, à créer une fois :

```bash
docker compose exec app php bin/console doctrine:database:create --env=test
docker compose exec app php bin/console doctrine:migrations:migrate --env=test
docker compose exec app php bin/phpunit
```

Pour tout arrêter :

```bash
docker compose down
```

Les données et les clés sont gardées. **`docker compose down -v` supprime aussi la base** : il faut alors reprendre les trois commandes du début. L'entrée du conteneur, les clés et la phrase de passe sont expliquées dans [docs/docker.md](docs/docker.md).

## Démarrage avec la Symfony CLI

Ici, PHP tourne sur votre machine. Docker ne sert qu'à la base. Si vous avez démarré l'API avec Docker, arrêtez-la d'abord avec `docker compose down` : les deux façons de démarrer utilisent la même base.

```bash
composer install
docker compose up -d --wait database
symfony console lexik:jwt:generate-keypair --skip-if-exists
symfony console doctrine:migrations:migrate
symfony console doctrine:fixtures:load
symfony serve -d
```

La troisième commande crée la paire de clés JWT dans `config/jwt/`, sauf si elle existe déjà. Git ignore ces fichiers.

L'API répond sur <https://127.0.0.1:8000/api/products>. Cette adresse est en HTTPS : si `curl` refuse le certificat, suivez [la documentation de la Symfony CLI](https://symfony.com/doc/8.2/setup/symfony_cli.html) ou ajoutez `-k` à la commande.

Les tests :

```bash
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test
symfony php bin/phpunit
```

Et pour tout arrêter :

```bash
symfony server:stop
docker compose down
```

Écrivez toujours `symfony console` et `symfony php`, jamais `php bin/console` ni `php bin/phpunit` seuls, dès qu'une commande utilise la base. La Symfony CLI trouve le port que Docker a choisi. Sans elle, l'adresse vient de [.env](.env), dont le port est [volontairement inutilisé](docs/docker.md#le-port-inutilisé-de-env) : la commande échoue. Ne la « réparez » pas en écrivant `5432` : ce port appartient souvent à un autre projet.

## L'image publiée

Après chaque fusion sur `main`, la CI publie l'image sur GHCR :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:dev
```

Elle porte les étiquettes `dev` et `sha-<commit>`, jamais `latest` : **c'est une image de formation, pas une image de production**. Elle tourne sans `root`, et refuse de démarrer en production avec les secrets du dépôt. Voir [docs/docker.md](docs/docker.md#limage-publiée-sur-ghcr) et [docs/ci-cd.md](docs/ci-cd.md#le-job-publish).

## Les données de démonstration

`doctrine:fixtures:load` crée trois comptes, quatre catégories et douze produits, toujours les mêmes. Leurs dates viennent d'une horloge figée au 1er décembre 2026, 10 h UTC. Les données sont dans [AppFixtures](src/DataFixtures/AppFixtures.php).

| Compte | Mot de passe | Rôles |
|---|---|---|
| `admin@example.com` | `motdepasse` | `ROLE_ADMIN` : gère le catalogue |
| `alice@example.com` | `motdepasse` | `ROLE_USER` : lit le catalogue, gère ses favoris |
| `bob@example.com` | `motdepasse` | `ROLE_USER` |

Ces mots de passe sont publics : ils ne servent qu'à la démonstration.

| Catégorie | Produits (prix en centimes, stock) |
|---|---|
| Papeterie | Carnet à points A5 (490, 120), Stylo plume (2400, 35), Trousse en toile (1290, **0**) |
| Maison | Bougie de cire de soja (1890, 40), Plaid en laine (8900, 8), Tasse en grès (1450, 60) |
| Cuisine | Planche à découper en hêtre (3290, 15), Couteau d'office (1990, 25), Théière en fonte (5500, 6) |
| Jardin | Sécateur de précision (2790, 18), Arrosoir en zinc (3490, 9), Graines de basilic (590, 200) |

La Trousse en toile est le seul produit hors stock. Aucun favori n'est créé : ils appartiennent à chacun.

Les identifiants changent à chaque chargement : les fixtures vident les tables, mais PostgreSQL ne remet pas ses compteurs à zéro. Lisez-les dans les listes.

## Ce que fait l'API

| Ressource | Routes | Lecture | Écriture |
|---|---|---|---|
| Catégories | `/api/categories`, `/api/categories/{id}` | Publique | `ROLE_ADMIN` |
| Produits | `/api/products`, `/api/products/{id}` | Publique, filtrable par nom, catégorie, prix et stock, triable | `ROLE_ADMIN` |
| Favoris | `/api/favorites`, `/api/favorites/{id}` | `ROLE_USER`, **les siens seulement** | `ROLE_USER` |
| Authentification | `/api/auth/login`, `/api/auth/refresh`, `/api/auth/logout` | | Publique |
| Le compte connecté | `/api/me` | `ROLE_USER` | |
| Documentation | `/api/docs`, `/api/docs.jsonopenapi` | Publique | |

Le tableau complet, méthode par méthode, avec les codes d'erreur, est dans [docs/api.md](docs/api.md).

## Les contrôles de qualité

```bash
symfony php bin/phpunit
php bin/console cache:warmup
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/php-cs-fixer check
```

Dans l'ordre : lancer les tests, mettre à jour le cache que PHPStan lit, chercher des erreurs dans le code sans l'exécuter, vérifier la mise en forme. Les commandes écrites sans `symfony` n'utilisent pas la base.

La couverture demande l'extension `pcov`, présente dans l'image Docker :

```bash
docker compose exec app php bin/phpunit --coverage-clover var/coverage/clover.xml
docker compose exec app php tests/verifier-couverture.php var/coverage/clover.xml 90
```

Deux scripts contrôlent l'API démarrée avec Docker :

```bash
bash tests/verifier-postgresql.sh http://localhost:8080
bash tests/verifier-api.sh
```

Le premier joue un parcours complet, dont dix rafraîchissements simultanés du même refresh token : un seul doit réussir. Le second lance la même image **en production**, sur le port 8081, et vérifie les jetons, les erreurs, l'utilisateur sans privilège et le refus des secrets de développement. Ils effacent ce qu'ils ont créé. Voir [la CI](docs/ci-cd.md#les-deux-contrôles-de-lapi).

## Limites connues

Elles sont assumées à ce niveau. Chacune renvoie à l'endroit où elle est expliquée.

**Les comptes :**

- **Pas d'inscription, ni de mot de passe oublié, ni de changement de mot de passe.** Les comptes viennent des fixtures.
- **Changer un mot de passe en base ne révoque rien** : les JWT restent valables jusqu'à leur expiration, les refresh tokens jusqu'à leur révocation. Voir [la fiche 6](docs/formations/06-deconnexion-et-revocation.md#ce-qui-reste-possible-après-une-déconnexion).

Ce qui n'est **pas** une limite : un administrateur rétrogradé perd ses droits à la requête suivante, et le JWT d'un compte supprimé est refusé tout de suite. Le compte est relu en base à chaque requête ; le claim `roles` du JWT n'est qu'informatif. Voir [la fiche 4](docs/formations/04-jwt-avec-lexik.md#ce-qui-reste-dans-le-jeton-et-ce-qui-est-relu).

**Les jetons :**

- **Le refresh token voyage dans le corps JSON, pas dans un cookie.** C'est le choix d'une application mobile, qui le garde dans le stockage sécurisé du téléphone. Une application web devrait le mettre dans un cookie `HttpOnly`, que Gesdinet sait gérer.
- **Une session rafraîchie au moins tous les 30 jours ne finit jamais** : chaque refresh token repart pour 30 jours, et `max_session_lifetime` n'est pas réglé. Voir [la fiche 5](docs/formations/05-refresh-token-et-rotation.md#une-session-sans-fin).
- **Deux rafraîchissements décalés ressemblent à un vol** : le second présente un jeton déjà échangé, et toute la session est révoquée. L'application doit sérialiser ses rafraîchissements. Voir [la fiche 5](docs/formations/05-refresh-token-et-rotation.md#la-course-entre-deux-rafraîchissements).
- **Un JWT non présenté à la déconnexion reste valable** jusqu'à son expiration, 15 minutes au plus. Voir [la fiche 6](docs/formations/06-deconnexion-et-revocation.md#ce-qui-reste-possible-après-une-déconnexion).
- **La détection de réutilisation à la déconnexion recopie une méthode `@internal` de Gesdinet** (`revokeTheChain()`) : elle est à relire à chaque mise à jour du bundle. Voir [la fiche 6](docs/formations/06-deconnexion-et-revocation.md#un-jeton-déjà-échangé-présenté-à-la-déconnexion).
- **`JWT_PASSPHRASE` de [.env](.env) est une valeur de développement, publique.** En production, elle vient de l'environnement ; le conteneur refuse de démarrer sinon.

**Le limiteur de connexion :**

- **Une rafale de tentatives simultanées passe la vérification du mot de passe avant d'être comptée** : Symfony 8.2 regarde la fenêtre (*peek*) sans consommer de jeton tant qu'elle est intacte. Une protection contre les rafales se met devant l'application, dans le proxy. Voir [la fiche 4](docs/formations/04-jwt-avec-lexik.md#le-limiteur-de-connexion).
- **La limite par adresse IP touche tous les utilisateurs derrière un même NAT** : 25 échecs par minute de quelques-uns bloquent la connexion des autres.
- **Pas de limite sur le rafraîchissement.** Gesdinet 3.2 a une option `rate_limiter` (par adresse IP ou par jeton, avec un limiteur déclaré sous `framework.rate_limiter`) : elle existe, mais elle n'est pas configurée ici, et `gesdinet:jwt:doctor` le signale.

**Les caches à partager :**

- **La liste de blocage des JWT, le registre des refresh tokens dépensés et les compteurs du limiteur vivent dans des caches sur fichiers**, dans `var/cache`. Avec plusieurs serveurs, il faut un cache partagé, comme Redis. Voir [base-de-donnees.md](docs/base-de-donnees.md#ce-qui-nest-pas-en-base).

**Les données :**

- **La propriété d'un favori n'a qu'une barrière**, l'extension Doctrine. Les tests de [FavoriteTest](tests/Api/FavoriteTest.php) sont sa garantie. Voir [la fiche 7](docs/formations/07-donnees-par-utilisateur.md#une-seule-barrière).
- **Une impasse de PostgreSQL (`40P01`) entre une suppression et une écriture simultanées donnerait une 500** : aucun processor ne rejoue la transaction. Voir [la fiche 7](docs/formations/07-donnees-par-utilisateur.md#le-doublon-et-la-course).
- **La migration des favoris crée un index redondant** sur `owner_id`, déjà couvert par l'index unique `(owner_id, product_id)`. Voir [base-de-donnees.md](docs/base-de-donnees.md#favorite--les-favoris).

**L'API :**

- **Le `PUT` est partiel** (`standard_put: false`) : un champ absent garde sa valeur. C'est un écart assumé à la RFC 9110. Voir [la fiche 1](docs/formations/01-api-platform-ressources.md#un-put-partiel).
- **Pas de `PATCH`, ni de cache HTTP, ni de CORS** : une page web d'une autre adresse ne peut pas appeler l'API.
- **Certains messages restent en anglais** : le `detail` des 405 et des 404 du routeur (avec l'adresse complète), celui des 422 de type (`This value should be of type Product.`), le `title` `An error occurred`, et les messages par défaut du Validator (`This value should not be blank.`), faute du composant Translation. Les messages écrits pour le projet sont en français. Voir [la fiche 1](docs/formations/01-api-platform-ressources.md#les-erreurs).
- **Les réponses aux valeurs de filtre invalides ne sont pas uniformes** : certaines sont ignorées, d'autres refusées en 400 ou 422. Voir [la fiche 3](docs/formations/03-filtres-et-pagination.md#les-valeurs-invalides).
- **En `application/json`, une liste est un tableau nu**, sans total ni liens de page. Voir [la fiche 1](docs/formations/01-api-platform-ressources.md#json-ld-et-hydra-contre-applicationjson).

**L'image et la CI :**

- **L'image publiée n'est pas une image de production** : outils de développement, fichiers `.env` du dépôt, mode `dev` par défaut, HTTP simple. Voir [docs/docker.md](docs/docker.md#une-image-de-formation-pas-de-production). L'image de production arrive en Junior++Nv5.
- **Le job `publish` reconstruit l'image** au lieu d'envoyer celle que le job `docker` a testée. Voir [docs/ci-cd.md](docs/ci-cd.md#la-limite--une-image-reconstruite-pas-celle-qui-a-été-testée).

## Documentation

| Document | Contenu |
|---|---|
| [docs/formations/index.md](docs/formations/index.md) | L'ordre de lecture et le parcours d'un rafraîchissement dans le code |
| [1. API Platform : des ressources](docs/formations/01-api-platform-ressources.md) | `#[ApiResource]`, opérations, groupes, JSON-LD, `PUT` partiel, documentation générée, comparaison avec Junior-Nv5 |
| [2. Les droits par opération](docs/formations/02-droits-par-operation.md) | `security:`, ExpressionLanguage, 401 contre 403, `securityMessage` |
| [3. Filtres et pagination](docs/formations/03-filtres-et-pagination.md) | `QueryParameter`, `api:upgrade-filter`, plafond de 50, valeurs invalides |
| [4. Le JWT avec Lexik](docs/formations/04-jwt-avec-lexik.md) | RS256, deux pare-feux, limiteur de connexion, ce qui est relu en base, les 401 |
| [5. Le refresh token et sa rotation](docs/formations/05-refresh-token-et-rotation.md) | Usage unique, familles, réutilisation, empreintes, la course |
| [6. Déconnexion et révocation](docs/formations/06-deconnexion-et-revocation.md) | Liste de blocage, JWT expiré, jeton déjà échangé, ce qui reste valable |
| [7. Des données par utilisateur](docs/formations/07-donnees-par-utilisateur.md) | Extension Doctrine, State Processor, 404 plutôt que 403, doublons |
| [8. Nouveautés de 8.2, alternatives, et la suite](docs/formations/08-nouveautes-8-2-et-alternatives.md) | `#[Route(firewall:)]`, `oidc_login`, GHCR, Junior++Nv2 |
| [docs/api.md](docs/api.md) | Toutes les routes, un parcours `curl` complet avec de vraies réponses |
| [docs/base-de-donnees.md](docs/base-de-donnees.md) | Les cinq tables, avec le schéma, et ce qui n'est pas en base |
| [docs/arborescence.md](docs/arborescence.md) | Chaque dossier et fichier du projet |
| [docs/versions.md](docs/versions.md) | PHP, Symfony et chaque paquet |
| [docs/docker.md](docs/docker.md) | Les conteneurs, l'entrée, l'utilisateur sans privilège, l'image publiée |
| [docs/ci-cd.md](docs/ci-cd.md) | Chaque étape de la CI, et la publication sur GHCR |

## Navigation dans le parcours

- Niveau précédent : [symfony-junior-nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5).
- Niveau suivant : [symfony-junior-plus-plus-nv2](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2) (à venir), un agrégateur météo qui appelle d'autres API.
- Il n'y a pas de test dans un navigateur ici : l'API n'a pas de pages. Les tests de bout en bout avec Panther arrivent en Junior++Nv4.

## Licence

MIT, voir [LICENSE](LICENSE).
