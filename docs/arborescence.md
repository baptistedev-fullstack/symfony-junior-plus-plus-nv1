# Arborescence du projet

Chaque dossier et fichier du projet, avec son rôle et son origine. La colonne « Origine » indique qui l'a créé : **écrit** veut dire écrit pour ce projet, **recette** veut dire créé par une [recette Flex](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md), **généré** veut dire créé par un outil. Un nom de commande, comme `make:entity`, dit laquelle. **Repris** veut dire copié d'un niveau précédent.

```text
Junior++Nv1/
├── .github/workflows/    Intégration continue et publication de l'image
├── bin/                  Exécutables du projet
├── config/               Configuration de Symfony, et les clés JWT (non versionnées)
├── docker/               L'entrée du conteneur et ses deux contrôles
├── docs/                 Documentation de formation
├── public/               Le point d'entrée du serveur web
├── src/                  Code PHP de l'application
├── tests/                Tests automatisés et scripts de contrôle
├── var/                  Cache et couverture (non versionné)
└── vendor/               Dépendances PHP (non versionné)
```

Il n'y a pas de dossier `templates/` ni `assets/` : la seule page HTML est Swagger UI, dont le gabarit vient d'API Platform.

## Racine

| Fichier | Rôle | Origine |
|---|---|---|
| [README.md](../README.md) | Présentation du niveau et démarrage | Écrit |
| [AGENTS.md](../AGENTS.md) | Consignes pour les assistants de code | Recette |
| [LICENSE](../LICENSE) | Licence MIT | Repris |
| [composer.json](../composer.json) | Les dépendances PHP demandées | Généré, puis complété |
| [composer.lock](../composer.lock) | Les versions exactes installées | Généré par Composer |
| [symfony.lock](../symfony.lock) | Les recettes appliquées | Généré par Flex |
| [Dockerfile](../Dockerfile) | L'image, publiée sur GHCR : base épinglée, utilisateur sans privilège, entrée, voir [docker.md](docker.md) | Repris, puis complété |
| [compose.yaml](../compose.yaml) | Les services `app` et `database`, et la phrase de passe des clés JWT | Recette pour `database`, écrit pour le reste |
| [compose.override.yaml](../compose.override.yaml) | Le port de la base publié sur votre machine seulement ; `root` pour le conteneur de développement | Recette, puis modifié |
| [.dockerignore](../.dockerignore) | Ce qui n'entre pas dans l'image, dont `.env.local` et les clés JWT | Repris, puis complété |
| [.env](../.env) | Les variables par défaut : la base, les chemins des clés JWT et leur phrase de passe **de développement** | Recette, puis modifié |
| [.env.dev](../.env.dev) | Les variables de `dev`, dont un `APP_SECRET` public | Recette |
| [.env.test](../.env.test) | Les variables de `test` | Recette |
| [.gitignore](../.gitignore) | Ce que Git ne suit pas, dont `config/jwt/*.pem`. La règle des clés de déchiffrement reste en dernière ligne | Recette, puis complété |
| [.editorconfig](../.editorconfig) | Le format des fichiers pour les éditeurs | Recette |
| [.symfony.local.yaml](../.symfony.local.yaml) | Les réglages du serveur local de la Symfony CLI | Recette |
| [phpunit.dist.xml](../phpunit.dist.xml) | La configuration de PHPUnit : échec sur toute dépréciation, l'extension qui annule les écritures, `src/Migrations` hors couverture | Recette, puis complété |
| [phpstan.dist.neon](../phpstan.dist.neon) | La configuration de PHPStan, au niveau 8, sur `src/`, `tests/` et `docker/` | Repris, puis complété |
| [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php) | Les règles de mise en forme | Recette |

Les fichiers `.env.local`, `.env.local.php` et `.env.*.local` sont personnels : Git les ignore, et l'image ne les contient pas.

## `.github/workflows/`

| Fichier | Rôle |
|---|---|
| [ci.yml](../.github/workflows/ci.yml) | La CI GitHub Actions, et la publication de l'image sur GHCR, voir [ci-cd.md](ci-cd.md) |

## `bin/`

| Fichier | Rôle | Origine |
|---|---|---|
| [console](../bin/console) | Point d'entrée des commandes Symfony | Recette |
| [phpunit](../bin/phpunit) | Lanceur des tests | Recette |

## `config/`

| Fichier | Rôle | Origine |
|---|---|---|
| [bundles.php](../config/bundles.php) | Les bundles actifs par environnement | Flex |
| [services.yaml](../config/services.yaml) | Les classes de `src/` comme services, et l'authentificateur JWT du pare-feu `api` | Recette, puis complété |
| [routes.yaml](../config/routes.yaml) | Le chargement des routes par attributs (`/api/me`) | Recette |
| [routes/api_platform.yaml](../config/routes/api_platform.yaml) | Les routes des ressources d'API Platform, sous `/api` | Recette |
| [routes/auth.yaml](../config/routes/auth.yaml) | **Les trois routes `POST /api/auth/*`**, sans contrôleur : les pare-feux répondent avant | Écrit |
| [routes/security.yaml](../config/routes/security.yaml) et [routes/framework.yaml](../config/routes/framework.yaml) | Les routes de la sécurité, et l'aperçu des pages d'erreur en `dev` | Recette |
| [preload.php](../config/preload.php) | Une optimisation de `prod`, inutilisée ici | Recette |
| [reference.php](../config/reference.php) et [schema.json](../config/schema.json) | La description de toutes les options, à ne pas modifier | Généré |
| [packages/security.yaml](../config/packages/security.yaml) | **Les pare-feux `login` et `api`, le limiteur de connexion, la déconnexion**, voir [la fiche 4](formations/04-jwt-avec-lexik.md) | Recette, puis réécrit |
| [packages/lexik_jwt_authentication.yaml](../config/packages/lexik_jwt_authentication.yaml) | **Les clés, la durée du JWT (900 s), la liste de blocage** | Recette, puis complété |
| [packages/gesdinet_jwt_refresh_token.yaml](../config/packages/gesdinet_jwt_refresh_token.yaml) | **La durée du refresh token (30 jours), l'usage unique, les empreintes, la détection de réutilisation**, voir [la fiche 5](formations/05-refresh-token-et-rotation.md) | Recette, puis complété |
| [packages/api_platform.yaml](../config/packages/api_platform.yaml) | Le titre, les formats `jsonld` et `json`, les erreurs du routeur en `problem+json`, les 422 regroupées | Recette, puis complété |
| [packages/lock.yaml](../config/packages/lock.yaml) | Le verrou du limiteur de connexion, dans PostgreSQL | Recette, puis réécrit |
| [packages/framework.yaml](../config/packages/framework.yaml) | Le secret, la langue française, et le niveau de journal de deux erreurs du client | Recette, puis complété |
| [packages/doctrine.yaml](../config/packages/doctrine.yaml) | La connexion, les entités et le suffixe `_test` | Recette |
| [packages/doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml) | Le dossier des migrations, `src/Migrations` | Recette |
| [packages/dama_doctrine_test_bundle.yaml](../config/packages/dama_doctrine_test_bundle.yaml) | L'annulation des écritures après chaque test | Recette |
| [packages/routing.yaml](../config/packages/routing.yaml) | L'adresse des liens hors d'une requête, `DEFAULT_URI` | Recette |
| [packages/twig.yaml](../config/packages/twig.yaml) | Twig, pour la seule page Swagger UI | Recette |
| [packages/cache.yaml](../config/packages/cache.yaml) et [packages/validator.yaml](../config/packages/validator.yaml) | Les réglages par défaut du cache et de la validation, en commentaire | Recette |
| `jwt/private.pem` et `jwt/public.pem` | **La paire de clés JWT**, créée par `lexik:jwt:generate-keypair`. Jamais versionnée, jamais dans l'image | Générée sur chaque machine |

## `docker/`

| Fichier | Rôle | Origine |
|---|---|---|
| [entrypoint.sh](../docker/entrypoint.sh) | L'entrée du conteneur : secrets, clés, puis FrankenPHP, voir [docker.md](docker.md#lentrée-du-conteneur) | Écrit |
| [verifier-secrets-prod.php](../docker/verifier-secrets-prod.php) | En production, refuse les secrets vides ou ceux du dépôt | Écrit |
| [verifier-cles-jwt.php](../docker/verifier-cles-jwt.php) | Exige les deux fichiers de clés, non vides | Écrit |

## `docs/`

| Fichier | Rôle |
|---|---|
| [api.md](api.md) | Toutes les routes, un parcours `curl` complet, la documentation générée |
| [arborescence.md](arborescence.md) | Ce document |
| [versions.md](versions.md) | Les versions et les paquets |
| [base-de-donnees.md](base-de-donnees.md) | Les cinq tables, et ce qui n'est pas en base |
| [docker.md](docker.md) | Les conteneurs, l'entrée, l'utilisateur sans privilège, l'image publiée |
| [ci-cd.md](ci-cd.md) | La CI étape par étape, et la publication sur GHCR |
| [formations/index.md](formations/index.md) | L'ordre de lecture et le parcours d'un rafraîchissement dans le code |
| [formations/01-api-platform-ressources.md](formations/01-api-platform-ressources.md) | `#[ApiResource]`, opérations, groupes, JSON-LD, la documentation générée |
| [formations/02-droits-par-operation.md](formations/02-droits-par-operation.md) | `security:`, 401 contre 403, `ROLE_ADMIN` |
| [formations/03-filtres-et-pagination.md](formations/03-filtres-et-pagination.md) | `QueryParameter`, `api:upgrade-filter`, plafond, valeurs invalides |
| [formations/04-jwt-avec-lexik.md](formations/04-jwt-avec-lexik.md) | Le JWT, les clés, le pare-feu sans état, ce qui est relu en base |
| [formations/05-refresh-token-et-rotation.md](formations/05-refresh-token-et-rotation.md) | Deux jetons, la rotation, la réutilisation, les empreintes, la course |
| [formations/06-deconnexion-et-revocation.md](formations/06-deconnexion-et-revocation.md) | Révoquer le refresh token, bloquer le JWT, ce qui reste possible |
| [formations/07-donnees-par-utilisateur.md](formations/07-donnees-par-utilisateur.md) | Extension Doctrine, State Processor, 404 plutôt que 403 |
| [formations/08-nouveautes-8-2-et-alternatives.md](formations/08-nouveautes-8-2-et-alternatives.md) | `#[Route(firewall:)]`, `oidc_login`, GHCR, la suite |

`docs/` n'entre pas dans le fonctionnement de l'API : la documentation de l'API elle-même est générée par API Platform.

## `public/`

| Fichier | Rôle | Origine |
|---|---|---|
| [index.php](../public/index.php) | Le contrôleur frontal | Recette |
| `bundles/` | Les fichiers CSS et JS de Swagger UI, copiés par `assets:install`. Non versionné | Généré par Composer |

## `src/`

| Fichier | Rôle | Origine |
|---|---|---|
| [Kernel.php](../src/Kernel.php) | Le cœur de l'application. Fixe le fuseau de PHP à UTC | Recette, puis complété |
| [Entity/User.php](../src/Entity/User.php) | Les comptes : courriel, rôles, mot de passe haché | `make:user`, puis complété |
| [Entity/Category.php](../src/Entity/Category.php) | **Ressource API Platform** : les catégories, lecture publique, écriture admin | `make:entity`, puis réécrit |
| [Entity/Product.php](../src/Entity/Product.php) | **Ressource API Platform** : les produits, leurs filtres et leur pagination | `make:entity`, puis réécrit |
| [Entity/Favorite.php](../src/Entity/Favorite.php) | **Ressource API Platform** : les favoris de chaque compte | `make:entity`, puis réécrit |
| [Entity/RefreshToken.php](../src/Entity/RefreshToken.php) | Le refresh token, hérité de Gesdinet | Recette de Gesdinet |
| [Repository/](../src/Repository/) | Les quatre dépôts Doctrine, sans requête propre | `make:entity` et `make:user` |
| [State/CatalogueWriteProcessor.php](../src/State/CatalogueWriteProcessor.php) | Les écritures du catalogue : `updatedAt`, et les conflits de la base rendus en 409 | Écrit |
| [State/FavoriteOwnerProcessor.php](../src/State/FavoriteOwnerProcessor.php) | **Le propriétaire d'un favori fixé par le serveur**, la validation rejouée, les doublons en 422 | `make:state-processor`, puis réécrit |
| [Doctrine/CurrentUserExtension.php](../src/Doctrine/CurrentUserExtension.php) | **Les favoris lus filtrés par le compte connecté** : celui d'un autre donne 404 | Écrit |
| [Controller/MeController.php](../src/Controller/MeController.php) | `GET /api/me` : le compte connecté et ses rôles | Écrit |
| [Security/ProblemJsonAuthenticationSubscriber.php](../src/Security/ProblemJsonAuthenticationSubscriber.php) | **Les 401, la 400 et la 429 de l'authentification en `problem+json`, en français** ; la déconnexion en 204 | Écrit |
| [Security/LogoutTolerantJwtAuthenticator.php](../src/Security/LogoutTolerantJwtAuthenticator.php) | L'authentificateur JWT de Lexik, qui laisse passer la déconnexion même avec un JWT expiré | Écrit |
| [Security/LogoutReuseDetectionListener.php](../src/Security/LogoutReuseDetectionListener.php) | Un refresh token déjà échangé présenté à la déconnexion révoque sa famille | Écrit |
| [OpenApi/AuthDocumentationDecorator.php](../src/OpenApi/AuthDocumentationDecorator.php) | Ajoute la déconnexion, `/api/me` et les erreurs de connexion au document OpenAPI | Écrit |
| [DataFixtures/AppFixtures.php](../src/DataFixtures/AppFixtures.php) | 3 comptes, 4 catégories et 12 produits de démonstration | Recette, puis réécrit |
| [Migrations/Version20261221215827.php](../src/Migrations/Version20261221215827.php) | Les comptes, le catalogue et les refresh tokens | `make:migration` |
| [Migrations/Version20261221230317.php](../src/Migrations/Version20261221230317.php) | Les favoris | `make:migration` |

## `tests/`

| Fichier | Rôle |
|---|---|
| [bootstrap.php](../tests/bootstrap.php) | Le démarrage des tests (recette) |
| [TrustedHostsTest.php](../tests/TrustedHostsTest.php) | Un hôte inconnu est refusé, les deux noms locaux sont acceptés |
| [object-manager.php](../tests/object-manager.php) | Ce que PHPStan lance pour connaître les types de Doctrine |
| [Api/AuthTestCase.php](../tests/Api/AuthTestCase.php) | **La base des tests d'API** : fixtures, connexion, rafraîchissement, déconnexion, forme d'une erreur |
| [Api/CatalogueTestCase.php](../tests/Api/CatalogueTestCase.php) | Les aides des tests du catalogue |
| [Api/LoginTest.php](../tests/Api/LoginTest.php) | Connexion, mauvais mot de passe, JWT absent, expiré ou modifié |
| [Api/LoginThrottlingTest.php](../tests/Api/LoginThrottlingTest.php) | 429 après cinq échecs, `Retry-After`, et le reste de l'API jamais limité |
| [Api/RefreshTokenTest.php](../tests/Api/RefreshTokenTest.php) | **Rotation, réutilisation refusée, famille révoquée**, empreintes en base, compte supprimé |
| [Api/RefreshTokenConcurrencyTest.php](../tests/Api/RefreshTokenConcurrencyTest.php) | **Deux rafraîchissements simultanés** : un 200, un 401 |
| [Api/LogoutTest.php](../tests/Api/LogoutTest.php) | Déconnexion, JWT bloqué, JWT expiré, rejeu à la déconnexion, admin rétrogradé, compte supprimé |
| [Api/AuthOpenApiTest.php](../tests/Api/AuthOpenApiTest.php) | Les routes d'authentification et leurs erreurs dans le document OpenAPI |
| [Api/CategoryTest.php](../tests/Api/CategoryTest.php) et [Api/ProductTest.php](../tests/Api/ProductTest.php) | Lecture publique, 401, 403, écriture admin, validation, `PUT` partiel, 409 |
| [Api/ProductFilterTest.php](../tests/Api/ProductFilterTest.php) | **Chaque filtre, le tri limité, le plafond de 50, les valeurs invalides** |
| [Api/CatalogueConcurrencyTest.php](../tests/Api/CatalogueConcurrencyTest.php) | Une catégorie supprimée pendant l'ajout d'un produit : 409, jamais 500 |
| [Api/FavoriteTest.php](../tests/Api/FavoriteTest.php) | **Chacun ses favoris**, 404 pour celui d'un autre, doublon en 422 |
| [Api/FavoriteConcurrencyTest.php](../tests/Api/FavoriteConcurrencyTest.php) | Deux ajouts simultanés du même favori : 201 et 422 |
| [Api/ErrorFormatTest.php](../tests/Api/ErrorFormatTest.php) | 400, 403, 404, 405, 406, 415, 422 en `problem+json` |
| [Api/ProductionErrorsTest.php](../tests/Api/ProductionErrorsTest.php) | Les mêmes erreurs avec un noyau de production : ni `trace` ni `class` |
| [State/CatalogueWriteProcessorTest.php](../tests/State/CatalogueWriteProcessorTest.php) et [State/FavoriteOwnerProcessorTest.php](../tests/State/FavoriteOwnerProcessorTest.php) | Les erreurs de la base attrapées par les processeurs |
| [Entity/ProductTest.php](../tests/Entity/ProductTest.php) | Le prix en centimes |
| [Repository/UserRepositoryTest.php](../tests/Repository/UserRepositoryTest.php) | La table `user` entre guillemets, le courriel unique |
| [Support/ConcurrentRequest.php](../tests/Support/ConcurrentRequest.php) et [Support/concurrent-request.php](../tests/Support/concurrent-request.php) | Une requête jouée dans un autre processus PHP, qui peut attendre un verrou |
| [KernelTest.php](../tests/KernelTest.php) | Les dates relues en UTC |
| [Config/DatabaseConfigTest.php](../tests/Config/DatabaseConfigTest.php) | Le garde-fou : PostgreSQL, et la base `app_test` |
| [DataFixtures/AppFixturesTest.php](../tests/DataFixtures/AppFixturesTest.php) | Les données de démonstration, mots de passe hachés |
| [Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) | La cohérence de cette documentation avec le code et le document OpenAPI généré |
| [verifier-postgresql.sh](../tests/verifier-postgresql.sh) | Les contrôles de l'API en marche, dont dix rafraîchissements simultanés. PHPUnit ne le lance pas |
| [verifier-api.sh](../tests/verifier-api.sh) | Les jetons et les erreurs de l'image en production. PHPUnit ne le lance pas |
| [verifier-couverture.php](../tests/verifier-couverture.php) | Le seuil de couverture. PHPUnit ne le lance pas |

## Dossiers générés

Ces dossiers n'existent pas sur GitHub : ils sont recréés sur chaque machine et ignorés par Git.

| Dossier ou fichier | Contenu | Recréé par |
|---|---|---|
| `vendor/` | Le code des dépendances PHP | `composer install` |
| `var/cache/` | La configuration compilée, et les caches `cache.app` (liste de blocage, jetons dépensés) et du limiteur | Symfony |
| `var/coverage/` | Le rapport de couverture | `bin/phpunit --coverage-clover` |
| `config/jwt/*.pem` | La paire de clés JWT | `lexik:jwt:generate-keypair`, ou l'entrée du conteneur |
| `public/bundles/` | Les fichiers de Swagger UI | `assets:install`, lancé par `composer install` |
| `.phpunit.cache/` et `.php-cs-fixer.cache` | Les caches de ces deux outils | Les outils |

Avec Docker, `vendor/` et `var/` sont propres au conteneur, voir [docker.md](docker.md#le-montage-du-projet-et-les-volumes-anonymes). Les données de PostgreSQL vivent dans le volume Docker `database_data`.
