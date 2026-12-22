# 2. Les droits par opération

## Ce que c'est

Chaque opération d'API Platform peut porter une règle d'accès, l'option **`security`**. C'est une expression, évaluée avant que l'opération ne fasse quoi que ce soit :

```php
new Post(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.')
```

Si l'expression est fausse, la requête s'arrête : **401** si le client ne s'est pas identifié, **403** s'il est identifié mais n'a pas le droit.

## Pourquoi ça existe

Dans ce catalogue, tout le monde peut lire, seul l'administrateur peut écrire, et chacun ne gère que ses favoris. Ces règles changent d'une opération à l'autre de la même ressource : `GET /api/products` est public, `POST /api/products` ne l'est pas. Les poser sur l'opération elle-même les met à côté de ce qu'elles protègent, au lieu d'une liste d'adresses dans `security.yaml` qu'il faudrait tenir à jour à chaque nouvelle route.

## Où le voir dans ce projet

- [src/Entity/Product.php](../../src/Entity/Product.php) et [src/Entity/Category.php](../../src/Entity/Category.php) : lecture sans règle, écriture en `ROLE_ADMIN`.
- [src/Entity/Favorite.php](../../src/Entity/Favorite.php) : toutes les opérations en `ROLE_USER`.
- [src/Controller/MeController.php](../../src/Controller/MeController.php) : `#[IsGranted('ROLE_USER')]`, la même règle sur un contrôleur Symfony.
- [config/packages/security.yaml](../../config/packages/security.yaml) : `access_control`, réduit aux trois routes d'authentification.
- [src/Entity/User.php](../../src/Entity/User.php) : `getRoles()`, qui ajoute toujours `ROLE_USER`.
- [tests/Api/ProductTest.php](../../tests/Api/ProductTest.php), [tests/Api/ErrorFormatTest.php](../../tests/Api/ErrorFormatTest.php) et [tests/Api/ProductionErrorsTest.php](../../tests/Api/ProductionErrorsTest.php) : 401, 403, et le 403 en production.

## Comment lire ce code

### Les rôles

| Compte | Colonne `roles` | `getRoles()` | Peut |
|---|---|---|---|
| `alice@example.com`, `bob@example.com` | `[]` | `["ROLE_USER"]` | Lire le catalogue, gérer ses favoris |
| `admin@example.com` | `["ROLE_ADMIN"]` | `["ROLE_ADMIN", "ROLE_USER"]` | Tout cela, et écrire dans le catalogue |

`getRoles()` ajoute toujours `ROLE_USER` : tout compte connecté l'a. Il n'y a pas de hiérarchie de rôles dans `security.yaml` : l'administrateur a `ROLE_USER` parce que `getRoles()` le lui donne, comme à tout le monde.

**Les rôles sont relus en base à chaque requête**, pas lus dans le JWT. Un administrateur rétrogradé perd ses droits à la requête suivante. Pourquoi, et ce que le JWT contient : [la fiche 4](04-jwt-avec-lexik.md#ce-qui-reste-dans-le-jeton-et-ce-qui-est-relu).

### L'expression `security` et ExpressionLanguage

```php
new GetCollection(),
new Get(),
new Post(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
```

- `GetCollection` et `Get` n'ont pas de `security` : **la lecture est publique**.
- `is_granted('ROLE_ADMIN')` demande au système de sécurité de Symfony si le compte a ce rôle.

L'expression est écrite dans le langage du composant **ExpressionLanguage** de Symfony. On peut y écrire plus qu'un rôle : `is_granted('ROLE_USER') and object.getOwner() == user`, par exemple, où `object` est l'élément lu et `user` le compte connecté.

**Sans le paquet `symfony/expression-language`, toute opération qui a un `security` répond 500**, même celle que l'expression autoriserait. API Platform lève alors cette exception, dont le message apparaît en développement :

```text
The "symfony/expression-language" library must be installed to use the "security" attribute.
```

Rien ne prévient à l'installation : API Platform ne l'exige pas, puisque tout le monde n'utilise pas `security`. Ce projet l'a installé dès le départ (`composer require symfony/expression-language`).

### 401 ou 403

| Requête | Réponse | `detail` | Pourquoi |
|---|---|---|---|
| `POST /api/products` sans en-tête `Authorization` | 401 | `Jeton d'accès requis.` | Le client ne s'est pas identifié : qu'il le fasse, la réponse changera peut-être |
| `POST /api/products` avec le JWT d'alice | 403 | `Accès refusé.` | Le client est identifié, et n'a pas le droit : un autre JWT d'alice n'y changerait rien |
| `POST /api/products` avec le JWT de l'admin | 201 | | |

Le 401 n'est pas produit par API Platform. Quand l'expression est fausse pour un visiteur anonyme, le pare-feu de Symfony appelle son **point d'entrée** (`entry_point: jwt` dans [security.yaml](../../config/packages/security.yaml)), celui de Lexik, qui répond 401 avec `WWW-Authenticate: Bearer`. Ce point d'entrée est **obligatoire** dans ce pare-feu : il a deux authentificateurs (le JWT et le refresh token), et Symfony refuse de démarrer s'il ne sait pas lequel doit répondre. Le corps de ce 401 est converti en `problem+json` français : voir [la fiche 4](04-jwt-avec-lexik.md#les-401-en-problemjson).

### Le 403 en français, partout

Sans `securityMessage`, le `detail` du 403 change selon l'environnement :

| Environnement | `detail` |
|---|---|
| Développement et test | Le message de l'exception, en anglais : `Access Denied.`, ou un message plus détaillé venu de la décision de sécurité |
| Production | `Access Denied.` |

`securityMessage: 'Accès refusé.'` remplace le message de l'exception, et donc le `detail`, dans tous les environnements. C'est un réglage par opération : **il faut le répéter sur chaque opération protégée**. Une opération ajoutée sans lui retrouverait le message anglais. [ProductionErrorsTest](../../tests/Api/ProductionErrorsTest.php) vérifie le 403 avec un vrai noyau de production.

Sur les favoris, `securityMessage` ne sert presque jamais : tout compte connecté a `ROLE_USER`, et un anonyme reçoit le 401 du point d'entrée. Il est là pour la règle « chaque opération protégée a son message ».

### `access_control` presque vide

```yaml
access_control:
    - { path: ^/api/auth/(login|refresh|logout)$, roles: PUBLIC_ACCESS }
```

En Junior-Nv5, `access_control` portait toutes les règles, par adresse et par méthode. Ici, il ne garde qu'une ligne : les trois routes d'authentification sont publiques, puisqu'on y vient justement pour obtenir un jeton. Tout le reste est posé sur l'opération (`security`) ou sur le contrôleur (`#[IsGranted]`). Une route sans aucune règle est publique : c'est le cas des lectures du catalogue, voulues ainsi.

### Les favoris : un rôle ne suffit pas

`security: "is_granted('ROLE_USER')"` laisse passer tout compte connecté, alice comme bob. Il faut une seconde règle : chacun ne voit que ses favoris. Elle n'est pas écrite dans `security`, mais dans la requête SQL, par une extension Doctrine. Le favori de bob, demandé par alice, n'est pas trouvé : 404, et non 403. Voir [la fiche 7](07-donnees-par-utilisateur.md).

## À essayer

1. Sans jeton, puis avec celui d'alice, créez un produit, et comparez code, `detail` et `WWW-Authenticate` :

   ```bash
   curl -i -X POST http://localhost:8080/api/products -H 'Content-Type: application/json' -d '{}'
   curl -i -X POST http://localhost:8080/api/products -H "Authorization: Bearer $JWT" -H 'Content-Type: application/json' -d '{}'
   ```

2. Connectez-vous en `admin@example.com` et créez une catégorie : `-d '{"name":"Bureau","slug":"bureau"}'` sur `/api/categories`. Puis supprimez-la.
3. Retirez `securityMessage` du `Post` de [Product.php](../../src/Entity/Product.php), refaites la requête d'alice en développement, et lisez le `detail`. Lancez `symfony php bin/phpunit tests/Api/ErrorFormatTest.php`. Remettez l'option.
4. Retirez `security` du `Delete` de [Category.php](../../src/Entity/Category.php), lancez `symfony php bin/phpunit tests/Api/CategoryTest.php`, et lisez les tests qui échouent. Remettez l'option.
5. Lancez `symfony console debug:firewall api` : on y voit les authentificateurs et le point d'entrée.

## Commandes officielles utilisées

```bash
composer require symfony/expression-language
symfony console debug:firewall api
symfony console debug:config security
```

Documentation officielle : [la sécurité dans API Platform](https://api-platform.com/docs/core/security/), [les expressions de sécurité de Symfony](https://symfony.com/doc/8.2/security/expressions.html) et [les points d'entrée](https://symfony.com/doc/8.2/security/entry_point.html).

## À retenir

- `security` sur une opération pose sa règle ; sans règle, l'opération est publique.
- Sans `symfony/expression-language`, toute opération qui a un `security` répond 500.
- 401 : pas identifié, le point d'entrée répond. 403 : identifié, sans le droit.
- `securityMessage` donne le même 403 français partout ; il se répète sur chaque opération protégée.
- `access_control` ne garde que les routes publiques d'authentification.
- Les rôles sont relus en base à chaque requête ; la propriété d'un favori se contrôle dans la requête SQL.
