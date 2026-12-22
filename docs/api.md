# L'API

Toutes les routes de l'API avec le rôle qu'elles demandent, un parcours `curl` complet avec les réponses réelles, et la façon d'ouvrir la documentation générée. Le détail de chaque champ et de chaque paramètre est dans cette documentation, qu'API Platform produit à partir du code. [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) lit le document OpenAPI généré (`/api/docs.jsonopenapi`) et vérifie qu'il décrit exactement les routes du tableau ci-dessous.

## Les routes

« Public » veut dire : aucun jeton n'est demandé. `ROLE_USER` veut dire : un JWT valable dans l'en-tête `Authorization: Bearer <jeton>`, celui de n'importe quel compte. `ROLE_ADMIN` : le JWT du compte administrateur.

| Méthode | Chemin | Rôle requis | Succès | Erreurs |
|---|---|---|---|---|
| `POST` | `/api/auth/login` | Public | 200, `token`, `refresh_token` et `refresh_token_expiration` | 400, 401, 429 |
| `POST` | `/api/auth/refresh` | Public : le refresh token du corps prouve la session | 200, un nouveau JWT et un nouveau refresh token | 401 |
| `POST` | `/api/auth/logout` | Public : le refresh token du corps ; le JWT dans `Authorization`, s'il est envoyé, est bloqué | 204, sans corps | 400 |
| `GET` | `/api/me` | `ROLE_USER` | 200, le courriel et les rôles du compte | 401 |
| `GET` | `/api/categories` | Public | 200, une page de catégories | 400 |
| `POST` | `/api/categories` | `ROLE_ADMIN` | 201, la catégorie, avec `Location` | 400, 401, 403, 409, 415, 422 |
| `GET` | `/api/categories/{id}` | Public | 200, la catégorie | 404 |
| `PUT` | `/api/categories/{id}` | `ROLE_ADMIN` | 200, la catégorie modifiée | 400, 401, 403, 404, 409, 415, 422 |
| `DELETE` | `/api/categories/{id}` | `ROLE_ADMIN` | 204, sans corps | 401, 403, 404, 409 |
| `GET` | `/api/products` | Public | 200, une page de produits, filtrable et triable | 400, 422 |
| `POST` | `/api/products` | `ROLE_ADMIN` | 201, le produit, avec `Location` | 400, 401, 403, 409, 415, 422 |
| `GET` | `/api/products/{id}` | Public | 200, le produit | 404 |
| `PUT` | `/api/products/{id}` | `ROLE_ADMIN` | 200, le produit modifié | 400, 401, 403, 404, 409, 415, 422 |
| `DELETE` | `/api/products/{id}` | `ROLE_ADMIN` | 204, sans corps ; ses favoris sont supprimés avec lui | 401, 403, 404 |
| `GET` | `/api/favorites` | `ROLE_USER` | 200, les favoris du compte, et seulement les siens | 401 |
| `POST` | `/api/favorites` | `ROLE_USER` | 201, le favori, au nom du compte connecté | 400, 401, 415, 422 |
| `GET` | `/api/favorites/{id}` | `ROLE_USER`, propriétaire du favori | 200, le favori | 401, 404 |
| `DELETE` | `/api/favorites/{id}` | `ROLE_USER`, propriétaire du favori | 204, sans corps | 401, 404 |

Quatre remarques sur ce tableau :

- **Le favori d'un autre compte répond 404, pas 403.** Pour l'API, il n'existe pas : un 403 dirait qu'il existe. Voir [la fiche 7](formations/07-donnees-par-utilisateur.md#404-plutôt-que-403).
- **Un mauvais JWT fait échouer même une lecture publique** : `GET /api/products/1` avec `Authorization: Bearer faux` répond 401 `Jeton d'accès invalide.`. Sans en-tête, la lecture passe. Le client apprend tout de suite que son jeton ne vaut plus rien.
- **`PUT` est partiel** : les champs absents du corps gardent leur valeur. Il n'y a pas de `PATCH` (405). L'écart à la norme HTTP est expliqué dans [la fiche 1](formations/01-api-platform-ressources.md#un-put-partiel).
- **409** : une catégorie qui a encore des produits ne se supprime pas, et deux écritures simultanées qui se contredisent (même nom de catégorie, catégorie supprimée pendant l'ajout d'un produit) sont départagées par la base. Voir [base-de-donnees.md](base-de-donnees.md#product--les-produits).

Toute erreur est un document `application/problem+json`. Une route inconnue sous `/api` donne 404, une méthode non prévue (`PATCH`, `GET /api/auth/logout`) donne 405 avec l'en-tête `Allow` : ces deux cas valent pour toutes les routes, et le tableau ne les répète pas. Le `detail` des 401, 403 et 429 est en français ; celui des 404 du routeur et des 405 est le message anglais de Symfony (voir les [limites](../README.md#limites-connues)).

### Les formats

| En-tête | Ce que l'API rend |
|---|---|
| Aucun, ou `Accept: application/ld+json` | JSON-LD : chaque objet a son `@id` (son adresse, l'IRI), une liste a `totalItems` et la vue de pagination `view` |
| `Accept: application/json` | JSON simple : une liste est un **tableau nu**, sans total ni liens de page |

Les écritures acceptent `Content-Type: application/ld+json` ou `application/json`. Un autre type donne 415. Une relation s'écrit par son IRI : `"category": "/api/categories/1"`, pas `"category": 1` (422). Les routes `/api/auth/*` et `/api/me` ne sont pas des ressources d'API Platform : elles reçoivent et rendent du JSON simple, jamais du JSON-LD. Pourquoi deux formats, et ce que JSON-LD apporte : [la fiche 1](formations/01-api-platform-ressources.md#json-ld-et-hydra-contre-applicationjson).

### Les paramètres de `GET /api/products`

| Paramètre | Exemple | Effet | Valeur inutilisable |
|---|---|---|---|
| `name` | `?name=thé` | Contient ce texte, sans tenir compte de la casse | Sans objet |
| `category` | `?category=/api/categories/2` | Les produits de cette catégorie, désignée par son IRI | Liste vide (`?category=2`, catégorie inconnue) |
| `priceCents[gt]`, `[gte]`, `[lt]`, `[lte]`, `[between]` | `?priceCents[between]=1000..3000` | Bornes sur le prix, en centimes | Ignorée (`?priceCents[gte]=abc`) |
| `stock[...]` | `?stock[gt]=0` | Les mêmes bornes sur le stock : `stock[gt]=0` donne les produits en stock | Ignorée |
| `order[name]`, `order[priceCents]`, `order[createdAt]` | `?order[priceCents]=desc` | Le tri, `asc` ou `desc` | 422 (`?order[priceCents]=sideways`) |
| `order[<autre champ>]` | `?order[stock]=asc` | Ignoré : seuls ces trois champs sont triables | |
| `page` | `?page=2` | La page, 10 produits par page | 400 (`?page=abc`, `?page=0`) |
| `itemsPerPage` | `?itemsPerPage=20` | La taille de la page, **50 au plus** | Plafonnée à 50 (`10000`) ; `0` ou `abc` donnent une page vide |

`GET /api/categories` n'a que `page` et `itemsPerPage`. `GET /api/favorites` a la pagination par défaut d'API Platform (30 par page, sans `itemsPerPage`). curl prend les crochets pour un motif à développer : ajoutez `-g` (`--globoff`) aux commandes qui en contiennent. Ce que chaque valeur donne, et pourquoi : [la fiche 3](formations/03-filtres-et-pagination.md).

### Les identifiants

`{id}` est un entier d'au plus neuf chiffres. `/api/products/99999999999` donne 404 (le routeur refuse l'adresse) : au-delà, l'identifiant ne tiendrait pas dans une colonne `integer` de PostgreSQL, et la base répondrait par une erreur 500.

## Un parcours complet avec `curl`

Les exemples supposent l'API démarrée avec Docker, sur <http://localhost:8080>, et les données de démonstration chargées ([le README](../README.md#démarrage-avec-docker)). Les trois comptes ont le mot de passe `motdepasse`.

**Ce sont de vraies réponses**, obtenues le 21 décembre 2026 avec le code de ce dépôt, servi en production (`APP_ENV=prod`) par le serveur local de la Symfony CLI (`symfony serve`, sans Docker pour PHP), puis revérifiées une à une le 22 décembre 2026 : seuls changent les identifiants, les jetons et les dates. Les en-têtes sont réduits à ceux qui comptent, et les jetons, raccourcis (`…`). Les corps sont tels que l'API les envoie : API Platform écrit `\/` pour `/`, ce qui ne change rien au JSON. En développement, les erreurs d'API Platform (403, 404, 422) ont en plus un champ `trace` : c'est le mode debug.

### 1. Se connecter

```bash
reponse=$(curl -s -X POST http://localhost:8080/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"alice@example.com","password":"motdepasse"}')
echo "$reponse"
```

```json
{"token":"eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9.eyJpYXQiOjE3OTc4OTcxMjQsImV4cCI6MTc5Nzg5ODAyNCwianRp…","refresh_token":"8c82f61cd4423120e65f9394c940ff015e744366afb0f81353295b52e38ea43a…","refresh_token_expiration":1800489124}
```

- `token` est le **JWT d'accès**, valable 15 minutes.
- `refresh_token` sert une fois, pendant 30 jours, à obtenir un nouveau JWT.
- `refresh_token_expiration` est sa date de fin, en secondes depuis 1970 : le 20 janvier 2027 à 23 h 52 UTC.

Gardez les deux jetons dans des variables du terminal :

```bash
JWT=$(echo "$reponse" | jq -r .token)
REFRESH=$(echo "$reponse" | jq -r .refresh_token)
curl -s http://localhost:8080/api/me -H "Authorization: Bearer $JWT"
```

```json
{"email":"alice@example.com","roles":["ROLE_USER"]}
```

Un mauvais mot de passe, ou un compte inconnu, donne la même réponse : l'API ne dit pas lequel des deux est faux (même statut, même corps ; le temps de réponse n'est ni égalisé ni mesuré dans ce projet).

```text
HTTP/1.1 401 Unauthorized
Content-Type: application/problem+json
Www-Authenticate: Bearer

{"type":"/errors/401","title":"Authentification requise","status":401,"detail":"Identifiants invalides."}
```

Après cinq échecs en une minute pour le même courriel, depuis la même adresse IP, même le bon mot de passe est refusé :

```text
HTTP/1.1 429 Too Many Requests
Content-Type: application/problem+json
Retry-After: 59

{"type":"/errors/429","title":"Trop de requêtes","status":429,"detail":"Trop de tentatives de connexion. Réessayez dans une minute."}
```

### 2. Lire le catalogue

Sans jeton, en JSON-LD :

```bash
curl -i 'http://localhost:8080/api/products?itemsPerPage=2'
```

```text
HTTP/1.1 200 OK
Content-Type: application/ld+json

{"@context":"\/api\/contexts\/Product","@id":"\/api\/products","@type":"Collection","totalItems":12,"member":[{"@id":"\/api\/products\/1","@type":"Product","id":1,"description":"Carnet de 96 pages, papier 90 g.","createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Carnet à points A5","category":"\/api\/categories\/1","priceCents":490,"stock":120,"inStock":true},{"@id":"\/api\/products\/2","@type":"Product","id":2,"createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Stylo plume","category":"\/api\/categories\/1","priceCents":2400,"stock":35,"inStock":true}],"view":{"@id":"\/api\/products?itemsPerPage=2&page=1","@type":"PartialCollectionView","first":"\/api\/products?itemsPerPage=2&page=1","last":"\/api\/products?itemsPerPage=2&page=6","next":"\/api\/products?itemsPerPage=2&page=2"},"search":{"@type":"IriTemplate","template":"\/api\/products{?name,category,priceCents,stock,order[name],order[priceCents],order[createdAt]}","variableRepresentation":"BasicRepresentation","mapping":[{"@type":"IriTemplateMapping","variable":"name","property":"name","required":false},{"@type":"IriTemplateMapping","variable":"category","property":"category","required":false},{"@type":"IriTemplateMapping","variable":"priceCents","property":"priceCents","required":false},{"@type":"IriTemplateMapping","variable":"stock","property":"stock","required":false},{"@type":"IriTemplateMapping","variable":"order[name]","property":"name","required":false},{"@type":"IriTemplateMapping","variable":"order[priceCents]","property":"priceCents","required":false},{"@type":"IriTemplateMapping","variable":"order[createdAt]","property":"createdAt","required":false}]}}
```

`totalItems` donne le total, `view` les pages voisines, `search` les filtres disponibles. Le prix est en centimes, `inStock` est calculé à partir du stock, et `description` manque quand elle est vide. La même page en JSON simple est un tableau nu, avec les accents échappés :

```bash
curl 'http://localhost:8080/api/products?itemsPerPage=2' -H 'Accept: application/json'
```

```json
[{"id":1,"description":"Carnet de 96 pages, papier 90 g.","createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Carnet à points A5","category":"\/api\/categories\/1","priceCents":490,"stock":120,"inStock":true},{"id":2,"createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Stylo plume","category":"\/api\/categories\/1","priceCents":2400,"stock":35,"inStock":true}]
```

Les produits du jardin, du plus cher au moins cher :

```bash
curl -g 'http://localhost:8080/api/products?category=/api/categories/4&order[priceCents]=desc&itemsPerPage=2' -H 'Accept: application/json'
```

```json
[{"id":11,"description":"Capacité de 5 litres.","createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Arrosoir en zinc","category":"\/api\/categories\/4","priceCents":3490,"stock":9,"inStock":true},{"id":10,"createdAt":"2026-12-01T10:00:00+00:00","updatedAt":"2026-12-01T10:00:00+00:00","name":"Sécateur de précision","category":"\/api\/categories\/4","priceCents":2790,"stock":18,"inStock":true}]
```

Alice n'est pas administratrice : elle ne peut pas écrire dans le catalogue.

```bash
curl -i -X POST http://localhost:8080/api/products -H "Authorization: Bearer $JWT" \
  -H 'Content-Type: application/ld+json' -d '{}'
```

```text
HTTP/1.1 403 Forbidden
Content-Type: application/problem+json

{"@context":"\/api\/contexts\/Error","@id":"\/api\/errors\/403","@type":"Error","title":"An error occurred","detail":"Accès refusé.","status":403,"type":"\/errors\/403","description":"Accès refusé."}
```

### 3. Ajouter un favori

```bash
curl -i -X POST http://localhost:8080/api/favorites -H "Authorization: Bearer $JWT" \
  -H 'Content-Type: application/ld+json' -d '{"product":"/api/products/2"}'
```

```text
HTTP/1.1 201 Created
Content-Type: application/ld+json
Location: /api/favorites/3

{"@context":"\/api\/contexts\/Favorite","@id":"\/api\/favorites\/3","@type":"Favorite","id":3,"createdAt":"2026-12-21T23:52:04+00:00","product":"\/api\/products\/2"}
```

Le corps ne contient que le produit. Le propriétaire est le compte du JWT, fixé par le serveur, et il n'apparaît jamais dans les réponses. Le même produit une seconde fois :

```text
HTTP/1.1 422 Unprocessable Entity
Content-Type: application/problem+json

{"@context":"\/api\/contexts\/ConstraintViolation","@id":"\/api\/validation_errors\/23bd9dbf-6b9b-41cd-a99e-4844bcf3077f","@type":"ConstraintViolation","status":422,"violations":[{"propertyPath":"product","message":"Ce produit est déjà dans vos favoris.","code":"23bd9dbf-6b9b-41cd-a99e-4844bcf3077f"}],"detail":"product: Ce produit est déjà dans vos favoris.","description":"product: Ce produit est déjà dans vos favoris.","type":"\/validation_errors\/23bd9dbf-6b9b-41cd-a99e-4844bcf3077f","title":"An error occurred"}
```

La liste ne contient que les favoris d'alice :

```bash
curl http://localhost:8080/api/favorites -H "Authorization: Bearer $JWT"
```

```json
{"@context":"\/api\/contexts\/Favorite","@id":"\/api\/favorites","@type":"Collection","totalItems":1,"member":[{"@id":"\/api\/favorites\/3","@type":"Favorite","id":3,"createdAt":"2026-12-21T23:52:04+00:00","product":"\/api\/products\/2"}]}
```

Sans jeton :

```text
HTTP/1.1 401 Unauthorized
Content-Type: application/problem+json
Www-Authenticate: Bearer

{"type":"/errors/401","title":"Authentification requise","status":401,"detail":"Jeton d'accès requis."}
```

### 4. Rafraîchir le JWT

Le JWT expire au bout de 15 minutes. L'application échange alors son refresh token contre une nouvelle paire :

```bash
reponse=$(curl -s -X POST http://localhost:8080/api/auth/refresh \
  -H 'Content-Type: application/json' -d "{\"refresh_token\":\"$REFRESH\"}")
echo "$reponse"
```

```json
{"token":"eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9.eyJpYXQiOjE3OTc4OTcxMjQsImV4cCI6MTc5Nzg5ODAyNCwianRp…","refresh_token":"2d3027a8c2be1a0959bb97e3991a1ca3a7d80ed82d44a60bf640da094da04c04…","refresh_token_expiration":1800489124}
```

Le refresh token a changé : c'est la **rotation**. L'ancien est supprimé.

### 5. Réutiliser l'ancien refresh token : refusé

Imaginons qu'un voleur ait copié l'ancien refresh token, `$REFRESH`, et le présente après le vrai propriétaire :

```bash
curl -i -X POST http://localhost:8080/api/auth/refresh \
  -H 'Content-Type: application/json' -d "{\"refresh_token\":\"$REFRESH\"}"
```

```text
HTTP/1.1 401 Unauthorized
Content-Type: application/problem+json
Www-Authenticate: Bearer

{"type":"/errors/401","title":"Authentification requise","status":401,"detail":"Jeton de rafraîchissement invalide."}
```

Ce n'est pas tout : un jeton déjà utilisé qui revient est le signe qu'une copie circule. Le serveur révoque **toute la famille** de jetons issue de cette connexion. Le nouveau refresh token, `2d3027a8…`, celui du vrai propriétaire, est refusé à son tour avec la même 401 : voleur et victime doivent se reconnecter. Voir [la fiche 5](formations/05-refresh-token-et-rotation.md#la-détection-de-réutilisation).

### 6. Se déconnecter

Alice se reconnecte (même commande qu'à l'étape 1, nouvelles variables `JWT` et `REFRESH`), puis se déconnecte. Le refresh token va dans le corps ; le JWT dans `Authorization`, pour qu'il soit refusé dès maintenant :

```bash
curl -i -X POST http://localhost:8080/api/auth/logout -H "Authorization: Bearer $JWT" \
  -H 'Content-Type: application/json' -d "{\"refresh_token\":\"$REFRESH\"}"
```

```text
HTTP/1.1 204 No Content
```

Le JWT, qui avait encore près de 15 minutes devant lui, est refusé :

```bash
curl -i http://localhost:8080/api/me -H "Authorization: Bearer $JWT"
```

```text
HTTP/1.1 401 Unauthorized
Content-Type: application/problem+json
Www-Authenticate: Bearer error="invalid_token"

{"type":"/errors/401","title":"Authentification requise","status":401,"detail":"Jeton d'accès invalide."}
```

Le refresh token aussi : `POST /api/auth/refresh` avec lui répond 401 `Jeton de rafraîchissement invalide.`. Une déconnexion sans corps est refusée :

```text
HTTP/1.1 400 Bad Request
Content-Type: application/problem+json

{"type":"/errors/400","title":"Requête invalide","status":400,"detail":"Jeton de rafraîchissement manquant."}
```

Une déconnexion avec un refresh token inconnu ou déjà révoqué répond 204 : se déconnecter deux fois réussit, et l'API ne dit rien d'un jeton qui n'est pas le sien. Ce qui se passe, et ce qui reste possible jusqu'à l'expiration : [la fiche 6](formations/06-deconnexion-et-revocation.md).

## Ouvrir la documentation générée

API Platform décrit l'API à partir du code : ressources, opérations, groupes de sérialisation, filtres et droits. Il sert cette description sous deux formes :

| Adresse | Contenu |
|---|---|
| <http://localhost:8080/api/docs> | **Swagger UI**, une page web qui présente chaque route, ses paramètres et ses réponses |
| <http://localhost:8080/api/docs.jsonopenapi> | Le document OpenAPI 3.2, en JSON, pour un programme |

Ouvrez la première dans un navigateur. Pour essayer une route protégée, cliquez sur **Authorize**, collez le JWT seul (sans `Bearer`), puis utilisez **Try it out** : la page appelle l'API depuis la même adresse, donc sans problème de CORS.

Le document se lit aussi en ligne de commande :

```bash
curl -s http://localhost:8080/api/docs.jsonopenapi | jq '.paths | keys'
```

Les trois routes `/api/auth/*` et `/api/me` ne sont pas des ressources d'API Platform. La connexion est décrite par Lexik, le rafraîchissement par Gesdinet, et la déconnexion et `/api/me` par [AuthDocumentationDecorator](../src/OpenApi/AuthDocumentationDecorator.php). Pourquoi cette documentation est générée, et ce qui change par rapport au contrat écrit à la main de Junior-Nv5 : [la fiche 1](formations/01-api-platform-ressources.md#la-documentation-générée).
