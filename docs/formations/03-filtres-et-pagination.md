# 3. Filtres et pagination

## Ce que c'est

Un **filtre** réduit une liste selon un paramètre de l'adresse : `?name=thé`, `?priceCents[lt]=2000`, `?order[priceCents]=desc`. La **pagination** découpe le résultat en pages : `?page=2`, `?itemsPerPage=20`.

API Platform fournit les deux. On déclare les filtres sur la ressource, avec leurs champs ; il les ajoute à la requête SQL, les décrit dans la documentation générée, et les annonce dans la réponse JSON-LD (`search`).

## Pourquoi ça existe

Une application mobile n'affiche jamais tout le catalogue d'un coup : elle cherche, trie, et charge la suite quand on fait défiler l'écran. Sans filtre côté serveur, elle téléchargerait tout pour trier elle-même. Sans plafond de pagination, un client pourrait demander un million de lignes en une requête, et occuper le serveur et la base.

En Junior-Nv5, ces filtres étaient des DTO lus par `#[MapQueryString]`, et une requête Doctrine écrite à la main dans le dépôt. Ici, ils sont déclarés.

## Où le voir dans ce projet

- [src/Entity/Product.php](../../src/Entity/Product.php) : `parameters:` et les réglages de pagination.
- [src/Entity/Category.php](../../src/Entity/Category.php) : la pagination seule.
- [config/packages/framework.yaml](../../config/packages/framework.yaml) : une page illisible journalisée en `info`, pas en `critical`.
- [tests/Api/ProductFilterTest.php](../../tests/Api/ProductFilterTest.php) : chaque filtre, le tri limité, les valeurs invalides, le plafond.

## Comment lire ce code

### `QueryParameter`, et pourquoi `#[ApiFilter]` est déprécié

```php
parameters: [
    'name' => new QueryParameter(filter: new PartialSearchFilter(), properties: ['name']),
    'category' => new QueryParameter(filter: new IriFilter(), properties: ['category']),
    'priceCents' => new QueryParameter(filter: new RangeFilter(), properties: ['priceCents']),
    'stock' => new QueryParameter(filter: new RangeFilter(), properties: ['stock']),
    'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name', 'priceCents', 'createdAt']),
],
```

Chaque entrée associe un **paramètre de l'adresse** à un **filtre** et aux **champs** qu'il touche :

| Filtre | Paramètre | Effet |
|---|---|---|
| `PartialSearchFilter` | `name` | Le nom contient le texte, sans tenir compte de la casse. `%` et `_` sont pris comme du texte, pas comme des jokers SQL |
| `IriFilter` | `category` | La catégorie est celle de cette IRI (`/api/categories/2`) |
| `RangeFilter` | `priceCents[gt]`, `[gte]`, `[lt]`, `[lte]`, `[between]` | Bornes sur le prix ; `between` s'écrit `1000..3000` |
| `RangeFilter` | `stock[...]` | Les mêmes, sur le stock |
| `SortFilter` | `order[name]`, `order[priceCents]`, `order[createdAt]` | Le tri, `asc` ou `desc` ; `:property` est remplacé par chaque champ de `properties` |

Jusqu'à API Platform 4.3, on écrivait les filtres avec l'attribut `#[ApiFilter]` :

```php
#[ApiFilter(SearchFilter::class, properties: ['name' => 'ipartial', 'category' => 'exact'])]
#[ApiFilter(RangeFilter::class, properties: ['priceCents', 'stock'])]
#[ApiFilter(OrderFilter::class, properties: ['name', 'priceCents', 'createdAt'])]
```

**Depuis la 4.4, cet attribut est déprécié**, et il disparaîtra en 6.0. Les raisons, d'après le changement d'API Platform : un filtre déclaré par `#[ApiFilter]` est lié à la classe entière, il agit sur toutes ses opérations, et son paramètre d'adresse se déduit du nom du champ. Un `QueryParameter` nomme explicitement le paramètre, peut se poser sur une seule opération, et décrit lui-même sa documentation et sa validation. `debug:container --deprecations` signale chaque `#[ApiFilter]` restant.

### `api:upgrade-filter` : une conversion à relire

API Platform fournit une commande qui réécrit les anciens attributs :

```bash
symfony console api:upgrade-filter 'App\Entity\Product' --dry-run
```

Elle a été lancée sur ce projet, après avoir d'abord écrit les filtres en `#[ApiFilter]`. Sa sortie : `[OK] 1 resource(s) would be upgraded`, avec `PartialSearchFilter`, `IriFilter`, deux `RangeFilter` et un `SortFilter`. **Mais son `SortFilter` n'avait pas de `properties`** : tout champ devenait triable, `order[stock]` compris. `properties: ['name', 'priceCents', 'createdAt']` a été ajouté à la main. Une commande officielle fait gagner du temps ; elle ne dispense pas de relire ce qu'elle a écrit.

[ProductFilterTest](../../tests/Api/ProductFilterTest.php) fige la restriction dans `testSortIsLimitedToDeclaredFields` : `?order[stock]=asc` est **ignoré**, la liste garde l'ordre par défaut.

### Pas de filtre sur `inStock`

`inStock` est calculé par une méthode PHP : il n'existe pas en base, et aucun filtre ne peut le chercher en SQL. Il faut filtrer sur le stock lui-même : `?stock[gt]=0` donne les produits en stock. `testFilterByStock` le vérifie (11 produits sur 12).

### La pagination et son plafond

```php
paginationItemsPerPage: 10,
paginationMaximumItemsPerPage: 50,
paginationClientItemsPerPage: true,
```

- 10 produits par page par défaut.
- `paginationClientItemsPerPage: true` autorise le client à choisir la taille avec `?itemsPerPage=20`. Sans cette option, le paramètre serait ignoré.
- **`paginationMaximumItemsPerPage: 50` plafonne ce choix** : `?itemsPerPage=10000` rend 50 produits, sans erreur. `testItemsPerPageIsCappedAt50` le vérifie.

Les favoris n'ont pas de réglage : ils ont la pagination par défaut d'API Platform, 30 par page, sans `itemsPerPage` client.

En JSON-LD, la réponse dit où sont les autres pages :

```json
"totalItems":12,
"view":{"@id":"/api/products?page=1","@type":"PartialCollectionView","first":"/api/products?page=1","last":"/api/products?page=2","next":"/api/products?page=2"}
```

Le préfixe `hydra:` des versions précédentes (`hydra:member`, `hydra:view`) n'est plus écrit par défaut : les clés sont `member` et `view`. En `application/json`, il n'y a ni total ni liens : voir [la fiche 1](01-api-platform-ressources.md#json-ld-et-hydra-contre-applicationjson).

### Les valeurs invalides

Un client se trompe, ou essaie. La règle de ce projet : **jamais une 500**. Chaque cas ci-dessous est figé par un test de [ProductFilterTest](../../tests/Api/ProductFilterTest.php), sur PostgreSQL, avec API Platform 5.1 :

| Requête | Réponse | Pourquoi |
|---|---|---|
| `?category=/api/categories/999999` | 200, liste vide | Un filtre qui ne trouve rien n'est pas une erreur |
| `?category=4` | 200, liste vide | `IriFilter` attend une IRI ; un identifiant seul ne correspond à rien |
| `?category=/api/categories/99999999999` | 200, liste vide | L'IRI ne correspond à aucune route ; elle n'arrive pas jusqu'à la base |
| `?priceCents[gte]=abc` | 200, **tous les produits** | Une borne illisible est ignorée |
| `?order[stock]=asc` | 200, ordre par défaut | Champ non déclaré : ignoré |
| `?order[priceCents]=sideways` | **422**, violation sur `order[priceCents]` | La valeur du tri est contrôlée : `asc` ou `desc` |
| `?page=abc`, `?page=0`, `?page=-3` | **400** `Page should not be less than 1` | Une page doit être un entier d'au moins 1 |
| `?itemsPerPage=10000` | 200, 50 produits | Le plafond |
| `?itemsPerPage=0` ou `abc` | 200, **liste vide** | Surprenant, mais sans erreur |
| `?page=99` | 200, liste vide | Une page au-delà de la dernière est vide (`testPageBeyondTheLastIsEmpty`) |
| `?unknown=x` | 200, tous les produits | Un paramètre inconnu est ignoré |

Les réponses ne sont pas uniformes : certaines valeurs sont ignorées, d'autres refusées. C'est le comportement d'API Platform, pas un choix du projet ; les tests le figent pour qu'un changement de version se voie. La 400 d'une page illisible est une erreur du client : [framework.yaml](../../config/packages/framework.yaml) la journalise au niveau `info`, au lieu de `critical` qui remplirait les journaux d'alertes.

La limite de la pagination par numéro de page est la même qu'en Junior-Nv5 : si la table change entre deux pages, un élément peut sauter ou revenir. Voir [la fiche 6 de Junior-Nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/06-pagination-et-filtres.md#la-limite-de-la-pagination-par-numéro).

## À essayer

1. Cherchez « arnet » en majuscules, au milieu d'un nom : `curl -s 'http://localhost:8080/api/products?name=ARNET' -H 'Accept: application/json' | jq '.[].name'`.
2. Les produits entre 10 et 30 €, du moins cher au plus cher : `curl -sg 'http://localhost:8080/api/products?priceCents[between]=1000..3000&order[priceCents]=asc' -H 'Accept: application/json' | jq '.[] | {name, priceCents}'`.
3. Comparez `?order[stock]=desc` et `?order[priceCents]=desc` : le premier est ignoré.
4. Lisez le gabarit des filtres dans la réponse JSON-LD : `curl -s http://localhost:8080/api/products | jq .search.template`.
5. Retirez `properties` du `SortFilter` de [Product.php](../../src/Entity/Product.php), refaites l'essai 3, puis lancez `symfony php bin/phpunit --filter testSortIsLimitedToDeclaredFields`. Remettez la ligne.
6. Lancez `symfony console api:upgrade-filter 'App\Entity\Product' --dry-run` : il n'y a plus rien à convertir.

## Commandes officielles utilisées

```bash
symfony console api:upgrade-filter 'App\Entity\Product' --dry-run
symfony console debug:container --deprecations
```

Documentation officielle : [les filtres et les paramètres](https://api-platform.com/docs/core/filters/) et [la pagination](https://api-platform.com/docs/core/pagination/).

## À retenir

- Les filtres se déclarent par `parameters:` et `QueryParameter` ; `#[ApiFilter]` est déprécié depuis API Platform 4.4.
- `api:upgrade-filter` convertit les anciens attributs, mais rend tous les champs triables : restreindre `properties` à la main.
- Un champ calculé ne se filtre pas en SQL : `stock[gt]=0` au lieu de `inStock`.
- `itemsPerPage` est plafonné à 50 ; au-delà, pas d'erreur, 50 éléments.
- Une valeur invalide est ignorée, ou refusée en 400 ou 422, selon le filtre ; jamais une 500. Les tests figent chaque cas.
