# Versions

Les versions de ce niveau. [tests/Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), [composer.json](../composer.json), au [Dockerfile](../Dockerfile) et à [compose.yaml](../compose.yaml) : le test échoue si une version ne correspond plus.

Pour lire une contrainte comme `8.2.*` ou `^5.1`, voir [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage. Version de l'image Docker. `composer.json` exige 8.5.12 au minimum |
| Symfony | `8.2.*` | Le framework. Les composants Symfony sont limités à cette branche |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, voir [docker.md](docker.md). L'image de base est épinglée par son digest, l'étiquette est en commentaire dans le [Dockerfile](../Dockerfile) |
| PostgreSQL | 16 | La base de données, image `postgres:16-alpine` lancée par [compose.yaml](../compose.yaml) |
| OpenAPI | 3.2.0 | Le format du document qu'API Platform génère sur `/api/docs.jsonopenapi` |

La CI demande PHP `8.5` : elle reçoit la dernière version disponible de cette branche.

Le numéro majeur de PostgreSQL apparaît aussi dans [.env](../.env) et dans [ci.yml](../.github/workflows/ci.yml). [DatabaseConfigTest](../tests/Config/DatabaseConfigTest.php) compare `.env` à `compose.yaml`. Rien ne vérifie la CI : en changeant de version, pensez-y.

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. Le `Dockerfile` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans l'image de PostgreSQL.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que c'est la version la plus récente de cette image. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Ce que ce niveau utilise de nouveau

| Nouveauté | Depuis | Où |
|---|---|---|
| Les filtres déclarés par `parameters:` et `QueryParameter`, au lieu de `#[ApiFilter]` (déprécié) | API Platform 4.4 | [Product.php](../src/Entity/Product.php), [la fiche 3](formations/03-filtres-et-pagination.md#queryparameter-et-pourquoi-apifilter-est-déprécié) |
| La classe de test `ApiPlatform\Test\ApiTestCase`, dans le paquet séparé `api-platform/test` | API Platform 5.0 | [AuthTestCase.php](../tests/Api/AuthTestCase.php) |
| `hash_tokens`, `reuse_detection` et les familles de refresh tokens | Gesdinet 3.2 | [gesdinet_jwt_refresh_token.yaml](../config/packages/gesdinet_jwt_refresh_token.yaml), [la fiche 5](formations/05-refresh-token-et-rotation.md) |
| L'option `firewall` de `#[Route]` (défaut de route `_firewall`) : expliquée, pas utilisée | 8.2 | [la fiche 8](formations/08-nouveautes-8-2-et-alternatives.md#routefirewall-et-pourquoi-il-ne-sert-pas-ici) |
| `oidc_login` : comparé au JWT, pas utilisé | 8.2 | [la fiche 8](formations/08-nouveautes-8-2-et-alternatives.md#oidc_login-comparé-au-jwt-maison) |
| La configuration du verrou à sa propre racine, `lock:` | 8.2 | [config/packages/lock.yaml](../config/packages/lock.yaml) |

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `api-platform/doctrine-orm` | v5.1.1 | Le lien entre API Platform et Doctrine : lecture, écriture, filtres et pagination des entités |
| `api-platform/symfony` | v5.1.1 | **API Platform** : les ressources, les opérations, JSON-LD, les erreurs et la documentation générée, voir [la fiche 1](formations/01-api-platform-ressources.md) |
| `doctrine/doctrine-bundle` | 3.4.2 | L'intégration de Doctrine dans Symfony |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations |
| `doctrine/orm` | 3.8.0 | L'ORM : les entités, leurs dépôts et l'`EntityManager` |
| `gesdinet/jwt-refresh-token-bundle` | v3.2.1 | **Les refresh tokens** : rotation, empreintes en base, détection de réutilisation, voir [la fiche 5](formations/05-refresh-token-et-rotation.md) |
| `lexik/jwt-authentication-bundle` | v3.2.0 | **Les JWT** : émission à la connexion, vérification à chaque requête, liste de blocage, voir [la fiche 4](formations/04-jwt-avec-lexik.md) |
| `symfony/asset` | v8.2.3 | Les adresses des fichiers CSS et JS de Swagger UI |
| `symfony/clock` | v8.2.3 | L'heure courante, que les tests peuvent fixer, et le type `DatePoint` |
| `symfony/console` | v8.2.3 | Les commandes `bin/console` |
| `symfony/dotenv` | v8.2.3 | La lecture des fichiers `.env` |
| `symfony/expression-language` | v8.2.3 | Les expressions `security:` des opérations. **Sans lui, toute opération qui en a une répond 500**, voir [la fiche 2](formations/02-droits-par-operation.md) |
| `symfony/flex` | v2.12.0 | Le plugin Composer qui applique les recettes |
| `symfony/framework-bundle` | v8.2.3 | Le cœur de Symfony |
| `symfony/lock` | v8.2.3 | Le verrou PostgreSQL du limiteur de connexion |
| `symfony/rate-limiter` | v8.2.3 | `login_throttling` : 5 tentatives de connexion par minute |
| `symfony/runtime` | v8.2.1 | Le démarrage de l'application depuis `public/index.php`, mode worker compris |
| `symfony/security-bundle` | v8.2.3 | Les pare-feux, la connexion et les rôles |
| `symfony/twig-bundle` | v8.2.3 | Le gabarit de la page Swagger UI, le seul HTML du projet |
| `symfony/uid` | v8.2.3 | Installé par la commande de création. Aucun code de ce niveau ne s'en sert |
| `symfony/validator` | v8.2.3 | Les contraintes des entités, et les 422 |
| `symfony/yaml` | v8.2.3 | La lecture des fichiers YAML de `config/` |

`symfony/translation` n'est pas installé : les messages par défaut du Validator restent en anglais (`This value should not be blank.`). Les messages écrits pour ce projet sont en français.

## Paquets de développement (`require-dev`)

| Paquet | Version | Rôle |
|---|---|---|
| `api-platform/test` | v5.1.1 | **`ApiTestCase` et son client**, la base des tests d'API |
| `dama/doctrine-test-bundle` | v8.8.0 | L'annulation des écritures en base après chaque test |
| `doctrine/doctrine-fixtures-bundle` | 4.3.1 | La commande `doctrine:fixtures:load`, qui **vide les tables des entités** avant de les remplir |
| `friendsofphp/php-cs-fixer` | v3.96.2 | La mise en forme du code |
| `phpstan/extension-installer` | 1.4.4 | Le chargement automatique des extensions de PHPStan |
| `phpstan/phpstan` | 2.4.1 | L'analyse du code sans l'exécuter |
| `phpstan/phpstan-doctrine` | 2.1.10 | Ce que PHPStan doit savoir de Doctrine |
| `phpstan/phpstan-phpunit` | 2.1.11 | Ce que PHPStan doit savoir de PHPUnit : les `assert*` précisent les types dans les tests |
| `phpstan/phpstan-symfony` | 2.1.3 | Ce que PHPStan doit savoir de Symfony |
| `phpunit/phpunit` | 13.5.7 | Le lancement des tests |
| `symfony/browser-kit` | v8.2.3 | Le navigateur simulé sur lequel repose le client de test |
| `symfony/css-selector` | v8.2.3 | Installé par `symfony/test-pack`. Inutile pour une API sans HTML |
| `symfony/http-client` | v8.2.3 | Les contrats du client HTTP, dont le client de test d'API Platform a besoin |
| `symfony/maker-bundle` | 1.68.0 | Les commandes `make:*` |

`pcov`, qui mesure la couverture, est une extension de PHP. Le [Dockerfile](../Dockerfile) l'installe dans l'image. Dans la CI, `setup-php` l'installe pour le job `quality`.

## Comment le projet a été créé

```bash
symfony new Junior++Nv1 --version=8.2
cd Junior++Nv1
composer config extra.symfony.docker true
composer config extra.symfony.allow-contrib true
composer config allow-plugins.phpstan/extension-installer true
composer require symfony/orm-pack symfony/security-bundle symfony/expression-language symfony/clock symfony/uid symfony/twig-bundle symfony/asset api-platform/symfony api-platform/doctrine-orm lexik/jwt-authentication-bundle gesdinet/jwt-refresh-token-bundle
composer require --dev symfony/test-pack symfony/http-client symfony/maker-bundle api-platform/test orm-fixtures dama/doctrine-test-bundle phpstan/phpstan phpstan/extension-installer phpstan/phpstan-symfony phpstan/phpstan-doctrine friendsofphp/php-cs-fixer
```

Puis, au fil des étapes : `composer require symfony/validator` (déclaré en dépendance directe), `composer require symfony/rate-limiter symfony/lock` (le limiteur de connexion et son verrou) et `composer require --dev phpstan/phpstan-phpunit`.

Quatre pièges, connus avant la construction grâce à un essai :

- **`api-platform/symfony` seul ne démarre pas** : `cache:clear` échoue (« Doctrine support cannot be enabled… ») tant que `api-platform/doctrine-orm` n'est pas installé.
- **La recette de Gesdinet vient du dépôt `recipes-contrib`**, que Flex ignore sans `allow-contrib` : d'où la deuxième ligne de configuration. Elle fournit l'entité `RefreshToken` et une route `/api/token/refresh`, remplacée ici par `/api/auth/refresh`. Si elle a été ignorée, `composer recipes:install gesdinet/jwt-refresh-token-bundle --force -n` l'applique après coup.
- **Sans `symfony/expression-language`**, toute opération qui a un `security:` répond 500.
- **Swagger UI demande `symfony/twig-bundle` et `symfony/asset`.**

Ensuite, chaque fichier que sait produire une commande officielle vient d'elle, puis a été adapté : `make:user`, `make:entity`, `make:migration`, `make:state-processor`, `lexik:jwt:generate-keypair` et `api:upgrade-filter`. Le dossier a un `+` dans son nom, que Composer et Docker Compose refusent : le paquet s'appelle `baptistedev-fullstack/symfony-junior-plus-plus-nv1`, et le projet Compose `junior-plus-plus-nv1`.

## Durée de vie

`php bin/console about` indique la fin de maintenance de Symfony 8.2, en juillet 2027 : ce n'est pas une version à support long. PostgreSQL 16 est maintenu [jusqu'en novembre 2028](https://www.postgresql.org/support/versioning/).
