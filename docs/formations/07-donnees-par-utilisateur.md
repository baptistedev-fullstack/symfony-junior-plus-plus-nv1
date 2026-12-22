# 7. Des données par utilisateur

## Ce que c'est

Les favoris sont des données **par utilisateur** : chaque compte a les siens, et ne voit que ceux-là. `GET /api/favorites` ne rend pas tous les favoris de la base, mais ceux du compte connecté. `POST /api/favorites` crée un favori pour le compte connecté, quel que soit le corps envoyé.

Deux outils d'API Platform font ce travail :

| Outil | Quand il agit | Ce qu'il fait ici |
|---|---|---|
| Une **extension Doctrine** | À la lecture, en ajoutant une condition à la requête SQL | `WHERE owner = <compte connecté>` |
| Un **State Processor** | À l'écriture | Fixe le propriétaire du favori, puis l'enregistre |

## Pourquoi ça existe

Une API qui lit un favori par son identifiant, sans regarder à qui il appartient, a une faille classique : **IDOR** (*Insecure Direct Object Reference*). Alice demande `/api/favorites/1`, puis `/api/favorites/2`, et lit les favoris des autres. C'est la première faille de l'OWASP API Security Top 10, sous le nom [BOLA](https://owasp.org/API-Security/editions/2023/en/0xa1-broken-object-level-authorization/) (*Broken Object Level Authorization*).

Un rôle ne suffit pas à l'éviter : alice et bob ont tous les deux `ROLE_USER`. Il faut une règle sur **chaque objet**. Et le client ne doit jamais pouvoir choisir le propriétaire : sinon, alice créerait des favoris au nom de bob.

## Où le voir dans ce projet

- [src/Entity/Favorite.php](../../src/Entity/Favorite.php) : la ressource, `owner` sans groupe d'écriture, la contrainte unique.
- [src/Doctrine/CurrentUserExtension.php](../../src/Doctrine/CurrentUserExtension.php) : la condition ajoutée à chaque lecture.
- [src/State/FavoriteOwnerProcessor.php](../../src/State/FavoriteOwnerProcessor.php) : le propriétaire, la validation rejouée, les erreurs de la base.
- [tests/Api/FavoriteTest.php](../../tests/Api/FavoriteTest.php) : chacun ses favoris, 404, doublon, produit supprimé.
- [tests/Api/FavoriteConcurrencyTest.php](../../tests/Api/FavoriteConcurrencyTest.php) : deux ajouts simultanés.
- [tests/State/FavoriteOwnerProcessorTest.php](../../tests/State/FavoriteOwnerProcessorTest.php) : un produit supprimé pendant l'ajout.

## Comment lire ce code

### La ressource

```php
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
        new Get(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
        new Post(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.', processor: FavoriteOwnerProcessor::class),
        new Delete(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
    ],
    normalizationContext: ['groups' => ['favorite:read']],
    denormalizationContext: ['groups' => ['favorite:write']],
    requirements: ['id' => '\d{1,9}'],
    order: ['id' => 'ASC'],
)]
```

- Pas de `Put` : un favori ne se modifie pas, on le supprime et on en crée un autre.
- **`owner` n'a aucun groupe** : il n'est ni lu ni écrit par l'API. Un client qui envoie `"owner": "/api/users/2"` n'est pas écouté. `product` a `favorite:write` : c'est le seul champ que le client choisit.

### La lecture : une extension Doctrine

```php
$owner = $queryNameGenerator->generateParameterName('owner');
$queryBuilder->andWhere(sprintf('%s.owner = :%s', $alias, $owner))->setParameter($owner, $user);
```

Avant d'exécuter une requête Doctrine pour une ressource, API Platform appelle toutes les **extensions** déclarées. [CurrentUserExtension](../../src/Doctrine/CurrentUserExtension.php) implémente les deux interfaces :

- `QueryCollectionExtensionInterface` : pour `GET /api/favorites` ;
- `QueryItemExtensionInterface` : pour `GET` et `DELETE /api/favorites/{id}`.

Elle ne touche qu'à la classe `Favorite`, et ajoute `owner = <compte connecté>`. Le favori d'un autre **n'est pas trouvé**. `generateParameterName()` donne un nom de paramètre unique : il ne heurte pas celui d'une autre extension, ou d'un filtre.

L'extension n'a pas besoin d'être déclarée : l'autoconfiguration de Symfony la repère par son interface.

**Sans compte connecté**, elle ajoute `1 = 0` : la requête ne rend rien. La lecture a lieu **avant** le contrôle `security` de l'opération ; sans cette ligne, un visiteur anonyme ferait lire tous les favoris, avant d'être refusé en 401. Il ne verrait rien, mais la base aurait travaillé pour rien.

### 404 plutôt que 403

| Requête d'alice | Réponse |
|---|---|
| `GET /api/favorites/1`, son favori | 200 |
| `GET /api/favorites/2`, le favori de bob | **404** |
| `DELETE /api/favorites/2`, le favori de bob | **404** |
| `GET /api/favorites/999`, qui n'existe pas | 404 |

Le favori de bob et un favori qui n'existe pas donnent **la même réponse**. Une 403 dirait « ce favori existe, mais il n'est pas à vous » : alice apprendrait combien de favoris existent, et lesquels. La 404 ne dit rien. C'est la recommandation de l'OWASP pour les données d'autrui. `testSomeoneElsesFavoriteIs404` vérifie les deux opérations.

En Junior-Nv5, la question ne se posait pas : il n'y avait pas de comptes, un jeton valide donnait tous les droits, et aucune donnée n'appartenait à personne. Ici, l'existence même d'un favori est privée.

### Une seule barrière

La règle de propriété n'est écrite **qu'à un endroit** : l'extension. Il n'y a pas de seconde barrière, comme `security: "object.getOwner() == user"` sur `Get` et `Delete`. C'est un choix :

- avec l'extension, un favori d'autrui donne 404 ; avec `security`, il donnerait 403, ce qu'on veut éviter ;
- les deux ensemble seraient redondants tant que l'extension marche.

Le risque : si l'extension cessait de s'appliquer (une nouvelle opération qui n'utilise pas Doctrine, un provider écrit à la main, une erreur de classe), rien d'autre ne protégerait les favoris. [FavoriteTest](../../tests/Api/FavoriteTest.php) est donc la vraie garantie : `testUserSeesOnlyTheirFavorites` et `testSomeoneElsesFavoriteIs404` échouent si l'extension disparaît. C'est une limite connue, voir [le README](../../README.md#limites-connues).

### L'écriture : un State Processor

```php
$data->setOwner($user);
$this->validator->validate($data, $operation->getValidationContext() ?? []);

try {
    return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
} catch (UniqueConstraintViolationException $exception) {
    // … 422 « Ce produit est déjà dans vos favoris. »
} catch (ForeignKeyConstraintViolationException $exception) {
    // … 422 « Ce produit n'existe plus. »
}
```

[FavoriteOwnerProcessor](../../src/State/FavoriteOwnerProcessor.php) a été créé par `make:state-processor`, puis complété. Il reçoit le processor `persist` d'API Platform, et l'entoure :

1. **Le propriétaire est le compte connecté**, pris dans `Security`, jamais dans le corps.
2. **La validation est rejouée.** API Platform valide l'objet **avant** le processor. À ce moment, `owner` est encore vide : `#[UniqueEntity(fields: ['owner', 'product'])]` cherchait un favori avec un propriétaire nul, n'en trouvait jamais, et laissait passer les doublons. Une fois `owner` fixé, la validation est relancée : le doublon est refusé en 422, avec le message de la contrainte.
3. **Les refus de la base deviennent des 422**, voir plus bas.

`testOwnerIsSetByTheServer` envoie un `owner` au nom de bob : le favori est créé pour alice.

### Le doublon et la course

Un même produit ne peut être qu'une fois dans les favoris d'un compte. La règle est posée deux fois :

| Où | Quand elle agit | Réponse |
|---|---|---|
| `#[UniqueEntity]`, rejouée par le processor | Avant l'écriture, par une requête `SELECT` | 422 `Ce produit est déjà dans vos favoris.` |
| L'index unique `UNIQ_FAVORITE_OWNER_PRODUCT` | À l'écriture, dans PostgreSQL | Une `UniqueConstraintViolationException` |

Pourquoi les deux ? Deux ajouts simultanés du même produit passent **tous les deux** le `SELECT` : aucun des deux favoris n'existe encore. Seul l'index unique arbitre vraiment. Le processor attrape son refus et rend **la même 422** que `#[UniqueEntity]` : même champ (`product`), même message, même code. Le client ne voit pas la différence.

[FavoriteConcurrencyTest](../../tests/Api/FavoriteConcurrencyTest.php) le prouve : le test insère lui-même le favori dans une transaction ouverte, lance deux ajouts dans deux processus PHP, attend qu'ils soient bloqués sur l'index unique, puis annule sa transaction. Résultat exigé : un 201, un 422, et un seul favori en base. Jamais une 500.

Le même processor attrape la **clé étrangère** : un produit supprimé entre la validation et l'écriture donne 422 `Ce produit n'existe plus.` sur `product`. Ce cas est trop étroit pour une course entre deux requêtes ; [FavoriteOwnerProcessorTest](../../tests/State/FavoriteOwnerProcessorTest.php) le provoque en appelant le processor avec un `persist` qui lève l'exception.

**Ce qui n'est pas traité : l'impasse.** Deux transactions qui s'attendent l'une l'autre (une suppression concurrente de produit ou de catégorie, croisée avec un ajout) peuvent finir en **interblocage** : PostgreSQL en annule une, avec l'erreur `40P01`, que Doctrine lève en `DeadlockException`. Ni ce processor ni [CatalogueWriteProcessor](../../src/State/CatalogueWriteProcessor.php) ne l'attrapent : ce serait une 500. Le bon traitement serait de rejouer la transaction. Ce cas n'a pas été reproduit ; c'est une limite connue.

### La suppression d'un produit

Les deux clés étrangères de `favorite` ont `ON DELETE CASCADE` : supprimer un produit supprime ses favoris, supprimer un compte aussi. `testDeletingAProductRemovesItsFavorites` le vérifie. Voir [base-de-donnees.md](../base-de-donnees.md#favorite--les-favoris).

## À essayer

1. Connectez alice, ajoutez le produit 2 à ses favoris, et notez l'`id` du favori. Connectez bob, et demandez ce favori : 404.
2. Avec le JWT de bob, essayez de le supprimer : 404 aussi. Avec celui d'alice : 204.
3. Ajoutez deux fois le même produit : lisez la 422.
4. Ajoutez un favori en envoyant aussi un `owner` : `-d '{"product":"/api/products/3","owner":"/api/users/1"}'`. Le champ est ignoré. Lisez à qui il appartient en base : `SELECT * FROM favorite;`.
5. Retirez la ligne `$this->validator->validate(...)` du processor, puis lancez `symfony php bin/phpunit tests/Api/FavoriteTest.php`. Le doublon est-il encore refusé ? Par qui ? Remettez la ligne.
6. Commentez la condition `andWhere` de l'extension, lancez `symfony php bin/phpunit tests/Api/FavoriteTest.php`, et lisez les tests qui échouent. Remettez la ligne.

## Commandes officielles utilisées

```bash
symfony console make:entity Favorite
symfony console make:state-processor
symfony console make:migration
symfony console debug:container --tag=api_platform.doctrine.orm.query_extension.collection
```

La dernière liste les extensions de collection, dont `CurrentUserExtension`. Documentation officielle : [les extensions](https://api-platform.com/docs/core/extensions/), [les State Processors](https://api-platform.com/docs/core/state-processors/) et [la sécurité](https://api-platform.com/docs/core/security/).

## À retenir

- Une extension Doctrine ajoute `owner = <compte connecté>` à chaque lecture : le favori d'un autre n'est pas trouvé.
- 404 plutôt que 403 : l'existence d'une donnée privée ne se dévoile pas.
- Le propriétaire est fixé par le serveur ; le client ne le choisit jamais.
- La validation qui dépend du propriétaire doit être rejouée une fois le propriétaire fixé.
- L'index unique est le seul vrai arbitre d'une course ; le processor rend son refus en 422.
- La règle de propriété n'a qu'une barrière, l'extension : les tests sont sa garantie.
