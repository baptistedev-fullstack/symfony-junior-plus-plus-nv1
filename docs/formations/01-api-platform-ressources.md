# 1. API Platform : des ressources au lieu de contrôleurs

## Ce que c'est

[API Platform](https://api-platform.com/) est un framework d'API construit sur Symfony. On ne lui écrit pas de contrôleurs : on lui décrit des **ressources**. Une ressource est une classe, ici une entité Doctrine, marquée par l'attribut `#[ApiResource]`. On y liste les **opérations** permises (lire une liste, lire un élément, créer, remplacer, supprimer), et API Platform fournit le reste : les routes, la lecture du corps, la validation, l'écriture en base, la pagination, les filtres, les erreurs et la documentation.

```php
#[ApiResource(operations: [new GetCollection(), new Get(), new Post(), new Put(), new Delete()])]
class Product
```

Ces cinq lignes donnent cinq routes : `GET /api/products`, `GET /api/products/{id}`, `POST /api/products`, `PUT /api/products/{id}` et `DELETE /api/products/{id}`.

## Pourquoi ça existe

En Junior-Nv5, chaque route de l'API de bibliothèque était écrite à la main : un contrôleur, un DTO d'entrée, un objet de sortie, un normaliseur d'erreurs, un paginateur, et un contrat OpenAPI de plusieurs centaines de lignes, vérifié par les tests. C'était le but : savoir ce qu'il y a sous une API. Mais ce code se ressemble d'une ressource à l'autre, et chaque nouvelle ressource le recopie.

API Platform fait ce travail commun une fois pour toutes. Le code du projet se concentre sur ce qui lui est propre : qui a le droit de faire quoi, à qui appartient un favori, ce qui se passe quand deux écritures se contredisent.

## Où le voir dans ce projet

- [src/Entity/Product.php](../../src/Entity/Product.php) : la ressource la plus complète, avec ses filtres et sa pagination.
- [src/Entity/Category.php](../../src/Entity/Category.php) : la même chose, sans filtre.
- [src/Entity/Favorite.php](../../src/Entity/Favorite.php) : une ressource dont chaque élément appartient à un compte, voir [la fiche 7](07-donnees-par-utilisateur.md).
- [config/packages/api_platform.yaml](../../config/packages/api_platform.yaml) : les réglages communs à toutes les ressources.
- [src/State/CatalogueWriteProcessor.php](../../src/State/CatalogueWriteProcessor.php) : ce qui s'ajoute à l'écriture standard.
- [config/routes/api_platform.yaml](../../config/routes/api_platform.yaml) : le préfixe `/api` des routes générées.
- [tests/Api/ProductTest.php](../../tests/Api/ProductTest.php) et [tests/Api/CategoryTest.php](../../tests/Api/CategoryTest.php) : chaque opération, ses succès et ses erreurs.

## Comment lire ce code

### Une ressource, ses opérations

```php
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Put(extraProperties: ['standard_put' => false], security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Delete(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
    ],
    normalizationContext: ['groups' => ['product:read']],
    denormalizationContext: ['groups' => ['product:write']],
    requirements: ['id' => '\d{1,9}'],
    paginationItemsPerPage: 10,
    paginationMaximumItemsPerPage: 50,
    paginationClientItemsPerPage: true,
    parameters: [ /* les filtres, voir la fiche 3 */ ],
)]
```

- **`operations`** liste ce qui existe. Ce qui n'y est pas répond 405 : il n'y a pas de `Patch`, donc `PATCH /api/products/1` est refusé.
- **`security`** et **`securityMessage`** posent les droits de chaque opération : voir [la fiche 2](02-droits-par-operation.md).
- **`processor`** remplace l'écriture standard par celle du projet, voir plus bas.
- **`requirements`** limite `{id}` à neuf chiffres. Sans cela, `GET /api/products/99999999999` arrivait jusqu'à PostgreSQL, qui refusait un nombre trop grand pour une colonne `integer` : une erreur 500. Avec, le routeur répond 404.
- **La pagination** est réglée par ressource : voir [la fiche 3](03-filtres-et-pagination.md).

### Le chemin d'une requête

Pour chaque opération, API Platform enchaîne les mêmes étapes. Ce sont des **providers** (qui fournissent l'objet) puis des **processors** (qui en font quelque chose) :

| Étape | Ce qui se passe | Une erreur ici donne |
|---|---|---|
| Lecture | L'élément est cherché en base (`Get`, `Put`, `Delete`) | 404 |
| Droits | L'expression `security` est évaluée | 401 ou 403 |
| Désérialisation | Le corps JSON devient un objet, en suivant les groupes d'écriture | 400 (JSON invalide), 415 (mauvais `Content-Type`), 422 (mauvais type) |
| Validation | Les contraintes `#[Assert\...]` de l'entité | 422, une violation par champ |
| Écriture | Le **processor** : `persist` et `flush` de Doctrine, ou `remove` | Selon le processor |
| Sérialisation | L'objet devient JSON, en suivant les groupes de lecture | |

C'est le parcours que Junior-Nv5 écrivait dans chaque contrôleur. Ici, on n'intervient qu'aux points prévus : l'expression `security`, les contraintes de validation, le processor.

### Les groupes de sérialisation

```php
#[Groups(['product:read', 'product:write'])]
private string $name,

#[Groups(['product:read'])]
private DatePoint $createdAt;
```

`normalizationContext` dit quels champs **sortent** (`product:read`), `denormalizationContext` quels champs **entrent** (`product:write`). `createdAt` n'a que `product:read` : il est rendu, mais un client qui l'envoie n'est pas écouté. `id` non plus : c'est PostgreSQL qui le choisit. [ProductTest](../../tests/Api/ProductTest.php) le vérifie dans `testClientCannotChooseTheDatesOrTheId`.

`isInStock()` n'est pas une propriété : c'est une méthode marquée `#[Groups(['product:read'])]`. Le Serializer la lit comme un champ calculé, `inStock`.

En Junior-Nv5, ce tri était fait par deux classes distinctes : un DTO d'entrée (`BookInput`) et un objet de sortie (`LoanView`). Ici, l'entité sert aux deux, et les groupes font le tri. C'est plus court, mais l'entité porte maintenant aussi le format de l'API.

### JSON-LD et Hydra contre `application/json`

API Platform parle par défaut **JSON-LD** (`application/ld+json`) : du JSON avec quelques champs en plus, qui commencent par `@`.

```json
{"@id":"/api/products/2","@type":"Product","id":2,"name":"Stylo plume","category":"/api/categories/1","priceCents":2400}
```

- **`@id`** est l'adresse de l'objet, son **IRI**. Une relation est écrite par l'IRI de l'objet lié : `"category":"/api/categories/1"`. Le client n'a pas à construire les adresses lui-même.
- **`@type`** est le type de l'objet.
- Une liste est une **collection Hydra** : `totalItems`, `member`, la vue de pagination `view` (`first`, `next`, `last`) et les filtres disponibles dans `search`. Hydra est un vocabulaire qui décrit les API en JSON-LD.

Ce projet accepte aussi **`application/json`**, déclaré dans [api_platform.yaml](../../config/packages/api_platform.yaml). Sans cette déclaration, un client qui demande `application/json` reçoit 406, et celui qui en envoie reçoit 415. En JSON simple, un objet perd ses champs `@`, mais une relation reste une IRI. Et **une liste devient un tableau nu**, sans `totalItems` ni liens de page : une application qui veut faire défiler le catalogue page par page doit demander JSON-LD, ou continuer tant qu'une page est pleine. [CategoryTest](../../tests/Api/CategoryTest.php) et [ProductTest](../../tests/Api/ProductTest.php) le vérifient dans `testPlainJsonIsAccepted`.

### Le processor : ce qui s'ajoute à l'écriture

API Platform écrit lui-même en base, avec son processor `persist` (ou `remove` pour un `DELETE`). [CatalogueWriteProcessor](../../src/State/CatalogueWriteProcessor.php) **décore** ces deux processors : il les appelle, et ajoute ce qui est propre au catalogue.

```php
if ($data instanceof Product && null !== $data->getId()) {
    $data->setUpdatedAt(new DatePoint());
}

return $this->guard($data, fn () => $this->persistProcessor->process($data, $operation, $uriVariables, $context));
```

- Un produit modifié reçoit l'heure de sa modification.
- `guard()` attrape les deux erreurs de la base qu'une requête simultanée peut provoquer : une clé étrangère (une catégorie supprimée pendant qu'on lui ajoute un produit) et une contrainte unique (deux catégories du même nom créées en même temps). Elles deviennent une 409 au lieu d'une 500. Voir [base-de-donnees.md](../base-de-donnees.md#product--les-produits).

### Un `PUT` partiel

Selon HTTP ([RFC 9110](https://www.rfc-editor.org/rfc/rfc9110#name-put)), `PUT` **remplace** la ressource entière : un champ absent du corps devrait disparaître ou reprendre sa valeur par défaut. API Platform suit cette règle par défaut : il construit un nouvel objet à partir du corps, puis copie toutes ses propriétés sur l'objet en base. `createdAt` compris : il était remis à l'heure courante à chaque `PUT`. C'est un défaut trouvé par les tests.

Ce projet règle `standard_put: false` sur ses deux `Put`. API Platform remplit alors l'objet existant avec les seuls champs reçus : **les champs absents gardent leur valeur**, et `createdAt` ne bouge pas. `PUT` se comporte donc comme un `PATCH`. C'est un **écart assumé** à la RFC, pour une raison de coût : un vrai `PUT` demanderait un processor qui recopie `createdAt`, et un mutateur que l'entité n'a pas. Un client qui veut vider la description l'envoie explicitement à `null`. [ProductTest](../../tests/Api/ProductTest.php) fige ce comportement dans `testPutOnlyChangesTheFieldsSent`.

### Les erreurs

API Platform rend ses erreurs en `application/problem+json` ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)), comme Junior-Nv5 le faisait à la main : `type`, `title`, `status`, `detail`, et `violations` pour une 422. En JSON-LD, il ajoute `@context`, `@id`, `@type` et `description`.

Deux réglages de [api_platform.yaml](../../config/packages/api_platform.yaml) complètent ce rendu :

- **`handle_symfony_errors: true`** : une route inconnue sous `/api`, ou une méthode refusée, sont rendues par API Platform en `problem+json`. Sans lui, Symfony les rendait lui-même, avec le champ `class` et, en développement, la trace.
- **`collect_denormalization_errors: true`** : un corps qui a plusieurs champs du mauvais type reçoit **une 422 avec une violation par champ**, au lieu d'une 400 sur le premier.

Deux limites de ces erreurs : le `title` est toujours `An error occurred`, et les messages qu'écrit Symfony lui-même restent en anglais (le 405, le 404 du routeur, les messages par défaut du Validator). Les messages écrits pour ce projet sont en français. Les 401 et la 429 ne viennent pas d'API Platform, mais de la sécurité : voir [la fiche 4](04-jwt-avec-lexik.md#les-401-en-problemjson).

En développement et en test, le mode debug ajoute un champ `trace` aux erreurs d'API Platform. En production, il n'y est pas : [ProductionErrorsTest](../../tests/Api/ProductionErrorsTest.php) le vérifie avec un vrai noyau `prod`.

### La documentation générée

API Platform décrit l'API à partir de ce qu'il sait d'elle : les ressources, les opérations, les groupes, les contraintes, les filtres, les droits. Il sert ce document sur `/api/docs.jsonopenapi`, et une page **Swagger UI** sur `/api/docs`. La façon de les ouvrir est dans [api.md](../api.md#ouvrir-la-documentation-générée).

Ce qui n'est pas une ressource d'API Platform n'y apparaît pas tout seul. Lexik y ajoute la connexion, Gesdinet le rafraîchissement, et [AuthDocumentationDecorator](../../src/OpenApi/AuthDocumentationDecorator.php) la déconnexion et `/api/me`. Le décorateur entoure la fabrique du document (`api_platform.openapi.factory`) : il reçoit le document déjà construit, et lui ajoute ses chemins. Sa priorité, `-50`, le place après Lexik (`0`) et Gesdinet (`-25`), pour qu'il trouve la connexion déjà décrite et lui ajoute ses réponses 401 et 429.

Le document est **généré**, donc toujours à jour avec le code. Il peut aussi changer sans qu'on le veuille : renommer une propriété renomme un champ de l'API. [AuthOpenApiTest](../../tests/Api/AuthOpenApiTest.php) vérifie les routes d'authentification, et [DocsConsistencyTest](../../tests/Docs/DocsConsistencyTest.php) vérifie que le tableau de [api.md](../api.md) décrit les mêmes routes que le document.

### Comparaison, fichier par fichier, avec Junior-Nv5

| Junior-Nv5, écrit à la main | Ici |
|---|---|
| [BookController.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Controller/BookController.php) : cinq méthodes, une par route | Cinq lignes dans `operations` de [Product.php](../../src/Entity/Product.php) |
| [BookInput.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Dto/BookInput.php) et [MapJsonPayload.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Api/MapJsonPayload.php) : un DTO validé, lu par `#[MapRequestPayload]` | Le groupe `product:write` et les contraintes de l'entité |
| L'ObjectMapper, qui copie le DTO dans l'entité | La désérialisation d'API Platform, qui remplit l'entité directement |
| [LoanView.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Dto/LoanView.php) : l'objet de sortie | Le groupe `product:read`, et `isInStock()` pour le champ calculé |
| [PaginationQuery.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Api/PaginationQuery.php) et [Paginated.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Api/Paginated.php) : bornes, `X-Total-Count` et `Link` | `paginationItemsPerPage` et `paginationMaximumItemsPerPage` ; `totalItems` et `view` en JSON-LD |
| [BookFilter.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Dto/BookFilter.php) et `BookRepository::paginate()` | `parameters:` et les filtres d'API Platform, voir [la fiche 3](03-filtres-et-pagination.md) |
| [ProblemNormalizer.php](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/src/Api/ProblemNormalizer.php) : le corps de toutes les erreurs, en français | Le rendu `problem+json` d'API Platform ; seuls les 401 et la 429 restent écrits à la main, dans [ProblemJsonAuthenticationSubscriber](../../src/Security/ProblemJsonAuthenticationSubscriber.php) |
| [openapi.yaml](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/openapi.yaml) : le contrat, écrit à la main, vérifié par les tests | `/api/docs.jsonopenapi`, généré ; un décorateur pour ce qui n'est pas une ressource |
| `BookRepository::lockForWriting()` : la ligne du livre verrouillée (`SELECT … FOR UPDATE`) contre les écritures simultanées | La base arbitre, et un processor transforme ses refus en 409 ou en 422 |

Ce qui ne change pas : la validation de Symfony, Doctrine, la sécurité de Symfony, et le format des erreurs. Ce qui est perdu : le contrôle complet de chaque message. Un 405 dit `No route found for "PATCH http://…": Method Not Allowed`, en anglais, avec l'adresse complète, là où Junior-Nv5 répondait en français.

## À essayer

1. Listez les routes : `symfony console debug:router`. Celles des ressources commencent par `_api_` ; `api_auth_*` et `api_me` sont celles du projet.
2. Demandez la même liste dans les deux formats, et comparez : `curl -s 'http://localhost:8080/api/categories'` puis la même commande avec `-H 'Accept: application/json'`.
3. Demandez du XML : `curl -i http://localhost:8080/api/products -H 'Accept: application/xml'`. Lisez le code (406) et le `detail`.
4. Retirez la ligne `json: ['application/json']` de [api_platform.yaml](../../config/packages/api_platform.yaml), relancez l'essai 2, puis lancez `symfony php bin/phpunit tests/Api/CategoryTest.php`. Remettez la ligne.
5. Connecté en administrateur, faites un `PUT` sur un produit avec seulement `{"stock": 3}` : le nom et le prix ne bougent pas, `updatedAt` change.
6. Ouvrez <http://localhost:8080/api/docs> et retrouvez, pour `POST /api/products`, les champs que le groupe `product:write` autorise.

## Commandes officielles utilisées

```bash
composer require api-platform/symfony api-platform/doctrine-orm
symfony console make:entity Product
symfony console make:state-processor
symfony console debug:router
symfony console debug:config api_platform
```

`make:entity` a créé les entités, réécrites ensuite avec leur attribut `#[ApiResource]`. Documentation officielle : [les opérations](https://api-platform.com/docs/core/operations/), [les groupes de sérialisation](https://api-platform.com/docs/core/serialization/), [les State Processors](https://api-platform.com/docs/core/state-processors/) et [la documentation OpenAPI](https://api-platform.com/docs/core/openapi/).

## À retenir

- Une ressource est une classe marquée `#[ApiResource]` ; ses opérations donnent les routes. Ce qui n'est pas listé répond 405.
- API Platform enchaîne lecture, droits, désérialisation, validation, écriture et sérialisation ; on intervient par `security`, les contraintes et le processor.
- Les groupes trient les champs qui entrent et ceux qui sortent.
- JSON-LD ajoute les IRI et la pagination Hydra ; en `application/json`, une liste est un tableau nu.
- Le `PUT` de ce projet est partiel (`standard_put: false`) : un écart assumé à la RFC.
- La documentation est générée, donc à jour ; elle reste à vérifier par des tests.
