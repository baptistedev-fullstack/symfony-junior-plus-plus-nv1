# Guide de formation : Junior++ Nv1

Ce guide accompagne la lecture du code. Vous n'avez rien à écrire : ouvrez chaque fiche à côté des fichiers qu'elle cite et suivez les liens. Chaque fiche propose quelques essais à faire soi-même.

Ce niveau ouvre le palier Junior++. C'est une API de catalogue pour une application mobile : un catalogue public, des comptes, des favoris par compte. Elle n'a pas de pages web, sauf la documentation générée. Vous la testerez avec `curl`.

## Ce que vous saurez expliquer à la fin

- Ce qu'API Platform fait à la place des contrôleurs écrits à la main, et ce qu'il reste à écrire.
- Comment poser un droit sur chaque opération, et pourquoi un anonyme reçoit 401 et un compte sans le droit 403.
- Comment déclarer des filtres et une pagination plafonnée, et ce qui arrive aux valeurs invalides.
- Ce que contient un JWT, ce qui est vérifié par sa signature, et ce qui est relu en base à chaque requête.
- Pourquoi un refresh token tourne à chaque usage, et comment un jeton volé se trahit.
- Ce que la déconnexion révoque, et ce qui reste valable 15 minutes de plus.
- Comment chaque compte ne voit que ses favoris, et pourquoi le favori d'un autre donne 404.
- Pourquoi deux nouveautés de Symfony 8.2 ne servent pas ici, et ce que la publication de l'image prépare.

## Ordre de lecture

Chaque fiche suit le même plan : ce que c'est, pourquoi ça existe, où le voir dans ce projet, comment lire ce code, à essayer, les commandes officielles utilisées, à retenir.

| Ordre | Fiche | Question à laquelle elle répond |
|---|---|---|
| 1 | [API Platform : des ressources](01-api-platform-ressources.md) | Comment une entité devient-elle une API complète ? |
| 2 | [Les droits par opération](02-droits-par-operation.md) | Qui a le droit de faire quoi, et où l'écrit-on ? |
| 3 | [Filtres et pagination](03-filtres-et-pagination.md) | Comment chercher, trier et découper une liste ? |
| 4 | [Le JWT avec Lexik](04-jwt-avec-lexik.md) | Comment un client prouve-t-il qui il est, à chaque requête ? |
| 5 | [Le refresh token et sa rotation](05-refresh-token-et-rotation.md) | Comment rester connecté sans garder un jeton long ? |
| 6 | [Déconnexion et révocation](06-deconnexion-et-revocation.md) | Comment rendre des jetons inutilisables avant leur expiration ? |
| 7 | [Des données par utilisateur](07-donnees-par-utilisateur.md) | Comment chacun ne voit-il que ses favoris ? |
| 8 | [Nouveautés de 8.2, alternatives, et la suite](08-nouveautes-8-2-et-alternatives.md) | Qu'aurait-on pu faire autrement, et que vient-il ensuite ? |

Lisez les fiches **dans l'ordre** pour la première lecture. Les fiches 1 à 3 décrivent le catalogue, sans authentification. Les fiches 4, 5 et 6 forment un bloc : le JWT, puis le refresh token qui le renouvelle, puis la déconnexion qui révoque les deux. La 7 réunit les deux moitiés : des données qui appartiennent à un compte. La 8 se lit à la fin.

Puis quatre documents de référence, à lire une fois et à rouvrir au besoin :

- [L'API](../api.md) : toutes les routes, un parcours `curl` complet avec de vraies réponses, et la documentation générée.
- [La base de données](../base-de-donnees.md) : les comptes, le catalogue, les favoris, les refresh tokens, et ce qui vit hors de la base.
- [Docker](../docker.md) : l'entrée du conteneur, l'utilisateur sans privilège, et l'image publiée.
- [CI/CD](../ci-cd.md) : ce que GitHub vérifie, la publication sur GHCR, et les deux scripts qui essaient le vrai serveur.

Deux autres servent de carte : [l'arborescence](../arborescence.md) et [les versions](../versions.md).

## Le parcours d'un rafraîchissement dans le code

Suivez un rafraîchissement, de la requête à la réponse. C'est la route la plus riche du niveau : elle n'a pas une ligne de contrôleur, et traverse trois bundles : la sécurité de Symfony, Gesdinet et Lexik.

```bash
curl -i -X POST http://localhost:8080/api/auth/refresh \
  -H 'Content-Type: application/json' -d '{"refresh_token":"<le jeton reçu à la connexion>"}'
```

Les fichiers de Gesdinet et de Lexik sont dans `vendor/` : ils ne sont pas dans le dépôt, mais vous pouvez les ouvrir après `composer install`.

### Le choix du pare-feu

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 1 | [config/routes/auth.yaml](../../config/routes/auth.yaml) | La route `api_auth_refresh`, en `POST`, sans contrôleur : elle doit exister pour que le routeur ne réponde pas 404 |
| 2 | [config/packages/security.yaml](../../config/packages/security.yaml) | `login` ne correspond pas (`^/api/auth/login$`) ; `api` correspond (`^/api`). Son `refresh_jwt.check_path` est `/api/auth/refresh` |
| 3 | [config/packages/security.yaml](../../config/packages/security.yaml) | `access_control` : la route est `PUBLIC_ACCESS` |

### L'authentification par le refresh token

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 4 | `vendor/gesdinet/jwt-refresh-token-bundle/src/Security/Http/Authenticator/RefreshTokenAuthenticator.php` | `supports()` : la requête vise le `check_path`. `authenticate()` lit `refresh_token` dans le corps |
| 5 | `vendor/gesdinet/jwt-refresh-token-bundle/src/Model/HashedRefreshTokenManager.php` | Le jeton présenté devient `sha256$…`, cherché dans la table `refresh_tokens` |
| 6 | `vendor/gesdinet/jwt-refresh-token-bundle/src/Security/ReuseDetection/RefreshTokenReuseDetector.php` | Ligne absente : le jeton a-t-il été dépensé ? Si oui, `revokeTheChain()` révoque la famille |
| 7 | [config/packages/gesdinet_jwt_refresh_token.yaml](../../config/packages/gesdinet_jwt_refresh_token.yaml) | `ttl`, `single_use`, `hash_tokens`, `reuse_detection` : ce qui règle les étapes 5 à 9 |
| 8 | [src/Entity/User.php](../../src/Entity/User.php) | Le compte relu par le fournisseur `app_user_provider` ; s'il n'existe plus, échec |

### Le succès

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 9 | `vendor/lexik/jwt-authentication-bundle/Security/Http/Authentication/AuthenticationSuccessHandler.php` | Le nouveau JWT, signé avec [la clé privée](../../config/packages/lexik_jwt_authentication.yaml), valable 900 secondes |
| 10 | `vendor/gesdinet/jwt-refresh-token-bundle/src/EventListener/AttachRefreshTokenOnSuccessListener.php` | `spend()` : l'ancien jeton noté dans le registre, puis supprimé ; `1 === delete()` départage deux appels simultanés |
| 11 | La même classe | `issueReplacementToken()` : le nouveau jeton, dans la même famille, ajouté à la réponse avec `refresh_token_expiration` |

### L'échec

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 12 | [src/Security/ProblemJsonAuthenticationSubscriber.php](../../src/Security/ProblemJsonAuthenticationSubscriber.php) | `onRefreshFailure()` : l'événement `gesdinet.refresh_token_failure` devient une 401 `problem+json`, `Jeton de rafraîchissement manquant.` ou `invalide.` |

Ce parcours est rejoué par [RefreshTokenTest](../../tests/Api/RefreshTokenTest.php), sa concurrence par [RefreshTokenConcurrencyTest](../../tests/Api/RefreshTokenConcurrencyTest.php), puis sur le vrai serveur par [verifier-postgresql.sh](../../tests/verifier-postgresql.sh) et [verifier-api.sh](../../tests/verifier-api.sh). Les aides de test communes (connexion, rafraîchissement, forme d'une erreur) sont dans [AuthTestCase](../../tests/Api/AuthTestCase.php).

## Déjà vu aux niveaux précédents

Ces sujets ne sont pas réexpliqués ici. Rouvrez la fiche correspondante si un point vous échappe.

| Sujet | Fiche | Ce qui sert dans ce niveau |
|---|---|---|
| HTTP et la requête | [Nv1 : 01-http-et-requete.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/01-http-et-requete.md) | Les méthodes, les en-têtes et les codes |
| Composer et Flex | [Nv1 : 02-composer-et-flex.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md) | Les recettes d'API Platform, de Lexik et de Gesdinet |
| Configuration et environnements | [Nv1 : 06-configuration-et-environnements.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/06-configuration-et-environnements.md) | `.env`, `.env.local`, `.env.test`, et `JWT_PASSPHRASE` |
| Les services et l'injection | [Nv2 : 02-injection-de-dependances.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv2/blob/main/docs/formations/02-injection-de-dependances.md) | La décoration des processors, `#[Autowire]` et le service enfant de l'authentificateur |
| L'ORM et les entités | [Nv3 : 01-orm-et-entites.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv3/blob/main/docs/formations/01-orm-et-entites.md) | Les attributs `#[ORM\...]` des quatre entités |
| Les migrations | [Nv3 : 03-migrations.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv3/blob/main/docs/formations/03-migrations.md) | Les deux migrations du niveau |
| La validation | [Nv4 : 04-validation.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv4/blob/main/docs/formations/04-validation.md) | Les contraintes des entités, et `#[UniqueEntity]` |
| Les relations entre entités | [Nv5 : 01-relations-entre-entites.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv5/blob/main/docs/formations/01-relations-entre-entites.md) | Un produit a une catégorie, un favori a un produit et un propriétaire |
| Les fixtures | [Nv5 : 02-fixtures.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv5/blob/main/docs/formations/02-fixtures.md) | Les comptes, catégories et produits de démonstration |
| Authentification | [Junior Nv1 : 01-authentification-et-autorisation.md](https://github.com/baptistedev-fullstack/symfony-junior-nv1/blob/main/docs/formations/01-authentification-et-autorisation.md) | Pare-feu, fournisseur d'utilisateurs, hachage des mots de passe et rôles |
| Les tests sur PostgreSQL | [Junior Nv1 : 08-tests-sur-postgresql.md](https://github.com/baptistedev-fullstack/symfony-junior-nv1/blob/main/docs/formations/08-tests-sur-postgresql.md) | La base `app_test`, et la transaction annulée après chaque test |
| Analyse statique et couverture | [Junior Nv1 : 09-analyse-statique-et-couverture.md](https://github.com/baptistedev-fullstack/symfony-junior-nv1/blob/main/docs/formations/09-analyse-statique-et-couverture.md) | PHPStan, PHP-CS-Fixer et le seuil de couverture |
| Les créneaux et la concurrence | [Junior Nv3 : 03-creneaux-et-concurrence.md](https://github.com/baptistedev-fullstack/symfony-junior-nv3/blob/main/docs/formations/03-creneaux-et-concurrence.md) | Deux requêtes pour la même ressource, et la base comme arbitre |
| Les commandes de la console | [Junior Nv4 : 06-commandes-console.md](https://github.com/baptistedev-fullstack/symfony-junior-nv4/blob/main/docs/formations/06-commandes-console.md) | Les commandes `symfony console` des essais |
| REST : verbes et codes | [Junior Nv5 : 01-rest-verbes-et-codes.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/01-rest-verbes-et-codes.md) | 201, 204, 401, 403, 404, 405, 409, 422 |
| Le Serializer et ses groupes | [Junior Nv5 : 02-serializer-et-groupes.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/02-serializer-et-groupes.md) | Les groupes `*:read` et `*:write` des ressources |
| Les erreurs en `problem+json` | [Junior Nv5 : 05-erreurs-problem-json.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/05-erreurs-problem-json.md) | Le format de toutes les erreurs, et la différence entre `dev` et `prod` |
| Pagination et filtres | [Junior Nv5 : 06-pagination-et-filtres.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/06-pagination-et-filtres.md) | Ce qu'API Platform fait à la place du code écrit à la main |
| Le jeton d'écriture | [Junior Nv5 : 07-jeton-d-ecriture.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/07-jeton-d-ecriture.md) | Le pare-feu sans état et `Authorization: Bearer`, avant le JWT |
| Le contrat OpenAPI | [Junior Nv5 : 08-contrat-openapi.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/08-contrat-openapi.md) | Le contrat écrit à la main, que la documentation générée remplace |

## Pour essayer

Voir l'API tourner aide à lire le code. Démarrez-la comme l'explique [le README](../../README.md#démarrage-avec-docker), puis suivez la partie « À essayer » de chaque fiche.

Trois conseils :

- Gardez vos jetons dans des variables du terminal. Les fiches écrivent `-H "Authorization: Bearer $JWT"` :

  ```bash
  REPONSE=$(curl -s -X POST http://localhost:8080/api/auth/login -H 'Content-Type: application/json' \
    -d '{"email":"alice@example.com","password":"motdepasse"}')
  JWT=$(echo "$REPONSE" | jq -r .token)
  REFRESH=$(echo "$REPONSE" | jq -r .refresh_token)
  ```

- Un JWT expire au bout de 15 minutes : reconnectez-vous, ou rafraîchissez. Cinq mauvais mots de passe de suite bloquent la connexion du compte une minute.
- Pour retrouver les données de départ, rechargez les fixtures. **Elles vident toutes les tables**, refresh tokens compris.

  ```bash
  docker compose exec app php bin/console doctrine:fixtures:load
  ```

Après un essai qui modifie un fichier du projet, `git status` et `git diff` montrent ce qu'il reste à remettre en place.

Quand vous avez fini, arrêtez tout. `down -v` supprime aussi la base :

```bash
docker compose down -v
```
