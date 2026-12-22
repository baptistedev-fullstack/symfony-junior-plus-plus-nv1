# 5. Le refresh token et sa rotation

## Ce que c'est

Un **refresh token** est un second jeton, rendu avec le JWT à la connexion. Il ne sert qu'à une chose : obtenir un nouveau JWT quand l'ancien a expiré, sans redemander le mot de passe.

| | JWT (jeton d'accès) | Refresh token |
|---|---|---|
| Forme | Signé, lisible, avec des claims | 128 caractères hexadécimaux au hasard, sans contenu |
| Durée | 15 minutes | 30 jours |
| Envoyé | À chaque requête, dans `Authorization: Bearer` | Seulement à `POST /api/auth/refresh` et `/api/auth/logout`, dans le corps JSON |
| Vérifié par | La signature | Une ligne en base |
| Révocable | Non, sauf liste de blocage | Oui : on supprime la ligne |

La **rotation** veut dire qu'un refresh token ne sert qu'**une fois**. Le rafraîchissement le supprime et en rend un nouveau :

```bash
curl -X POST http://localhost:8080/api/auth/refresh -H 'Content-Type: application/json' \
  -d '{"refresh_token":"8c82f61cd4423120…"}'
```

```json
{"token":"eyJ0eXAiOiJKV1Qi…","refresh_token":"2d3027a8…","refresh_token_expiration":1800489124}
```

Ce rafraîchissement a eu lieu dans la même seconde que la connexion : `refresh_token_expiration` est donc identique. Un rafraîchissement plus tard donnerait une échéance plus lointaine, voir [plus bas](#une-session-sans-fin).

[GesdinetJWTRefreshTokenBundle](https://github.com/markitosgv/JWTRefreshTokenBundle) ajoute ce second jeton à Lexik.

## Pourquoi ça existe

Un JWT ne se révoque pas : il est valable jusqu'à `exp`, par sa seule signature. On le garde donc court. Mais une application qui redemanderait le mot de passe toutes les 15 minutes serait inutilisable. Le refresh token est le compromis : long, mais **vérifié en base à chaque usage**, donc révocable. Un JWT volé sert 15 minutes au plus ; un refresh token volé sert jusqu'à ce qu'on le révoque, ou jusqu'à ce que la rotation trahisse le vol.

La rotation sert justement à repérer un vol. Si un voleur et le vrai client ont le même refresh token, le premier qui s'en sert le dépense. Quand l'autre essaie à son tour, le serveur voit revenir un jeton déjà dépensé : quelqu'un l'a copié. C'est la **détection de réutilisation**, recommandée par la [RFC 9700](https://www.rfc-editor.org/rfc/rfc9700#name-refresh-token-protection) (bonnes pratiques de sécurité d'OAuth 2.0).

## Où le voir dans ce projet

- [config/packages/gesdinet_jwt_refresh_token.yaml](../../config/packages/gesdinet_jwt_refresh_token.yaml) : durée, usage unique, empreintes, détection de réutilisation.
- [config/packages/security.yaml](../../config/packages/security.yaml) : `refresh_jwt` dans le pare-feu `api`.
- [src/Entity/RefreshToken.php](../../src/Entity/RefreshToken.php) : l'entité, héritée de Gesdinet, sans rien ajouter.
- [src/Migrations/Version20261221215827.php](../../src/Migrations/Version20261221215827.php) : la table `refresh_tokens`, voir [base-de-donnees.md](../base-de-donnees.md).
- [tests/Api/RefreshTokenTest.php](../../tests/Api/RefreshTokenTest.php) : rotation, réutilisation, famille, empreintes, expiration.
- [tests/Api/RefreshTokenConcurrencyTest.php](../../tests/Api/RefreshTokenConcurrencyTest.php) : deux rafraîchissements simultanés.

## Comment lire ce code

### La configuration

```yaml
gesdinet_jwt_refresh_token:
    refresh_token_class: App\Entity\RefreshToken
    ttl: 2592000
    single_use: true
    return_expiration: true
    hash_tokens:
        enabled: true
        accept_stored_in_the_clear: false
    reuse_detection:
        enabled: true
    api_platform:
        enabled: true
```

| Option | Effet |
|---|---|
| `ttl: 2592000` | 30 jours. Chaque refresh token, y compris celui d'un rafraîchissement, repart pour 30 jours |
| `single_use: true` | **La rotation** : le rafraîchissement supprime le jeton présenté et en crée un autre |
| `return_expiration: true` | Ajoute `refresh_token_expiration` aux réponses : l'application sait quand redemander le mot de passe |
| `hash_tokens` | En base, seulement l'empreinte du jeton, voir plus bas |
| `reuse_detection` | Un jeton dépensé qui revient révoque toute sa famille, voir plus bas |
| `api_platform.enabled` | Décrit `POST /api/auth/refresh` dans le document OpenAPI généré |

### Le chemin d'un rafraîchissement

`POST /api/auth/refresh` n'a pas de contrôleur. Le pare-feu `api` le prend en charge :

1. **`RefreshTokenAuthenticator`** de Gesdinet (activé par `refresh_jwt`) lit `refresh_token` dans le corps.
2. Il calcule l'empreinte du jeton et cherche la ligne en base, par **`HashedRefreshTokenManager`**.
3. **Ligne absente** : le **détecteur de réutilisation** regarde si ce jeton a été dépensé. Si oui, il révoque la famille. Dans tous les cas, 401.
4. **Ligne présente mais expirée** : 401.
5. Sinon, le compte est relu par le fournisseur d'utilisateurs : un compte supprimé donne 401 (`testDeletedUserCannotRefresh`).
6. L'authentification réussit. Lexik émet un nouveau JWT.
7. **`AttachRefreshTokenOnSuccessListener`** de Gesdinet **dépense** l'ancien jeton (il le note dans le registre des jetons dépensés, puis supprime sa ligne), crée le nouveau dans la même famille, et l'ajoute à la réponse.

Tout échec passe par l'événement `gesdinet.refresh_token_failure`, que [ProblemJsonAuthenticationSubscriber](../../src/Security/ProblemJsonAuthenticationSubscriber.php) transforme en 401 `problem+json`. Le parcours complet, fichier par fichier, est dans [l'index des fiches](index.md#le-parcours-dun-rafraîchissement-dans-le-code).

### Les empreintes en base

```text
 refresh_token                                                            | username
--------------------------------------------------------------------------+-------------------
 sha256$3f0c…(64 caractères hexadécimaux)                                 | alice@example.com
```

Avec `hash_tokens`, la colonne `refresh_token` ne contient pas le jeton, mais `sha256$` suivi de son empreinte SHA-256. Le jeton lui-même n'existe que chez le client. **Une copie de la table** (une sauvegarde qui fuit, une injection SQL en lecture) **ne permet pas de rafraîchir** : présenter l'empreinte comme jeton donne 401. `testRefreshTokensAreHashedInTheDatabase` le vérifie.

SHA-256 suffit ici, sans `password_hash()` : le jeton fait 64 octets tirés au hasard, impossible à deviner par force brute, contrairement à un mot de passe. `accept_stored_in_the_clear: false` refuse les anciens jetons stockés en clair : ce projet n'en a jamais eu.

### Les familles

Chaque connexion ouvre une **famille** : un identifiant commun (colonne `family`) à son refresh token et à tous ceux qui en descendent par rafraîchissement. Une connexion sur un téléphone et une autre sur une tablette font deux familles.

```text
connexion ──► jeton A ──refresh──► jeton B ──refresh──► jeton C      famille 1 (téléphone)
connexion ──► jeton X                                                famille 2 (tablette)
```

La famille permet de révoquer **une session**, sans toucher aux autres appareils du compte.

### La détection de réutilisation

Avec `reuse_detection`, chaque jeton dépensé est noté dans un **registre**, avec sa famille, **avant** que sa ligne soit supprimée : après, plus rien ne dirait que ce jeton a existé. Le registre vit dans `cache.app`, et garde chaque jeton 30 jours (la durée de vie d'un refresh token).

Quand un jeton absent de la base est présenté, Gesdinet consulte le registre :

| Le registre | Signification | Réponse |
|---|---|---|
| Ne connaît pas le jeton | Un jeton faux, ou expiré depuis longtemps | 401 |
| Connaît le jeton | **Quelqu'un présente un jeton déjà échangé** : il a été copié | 401, et **toute la famille est révoquée** |

Le scénario, figé par `testReusingARotatedTokenRevokesTheFamily` :

1. Alice se connecte : jeton A.
2. Un voleur copie A, et s'en sert le premier : il reçoit B. A est dépensé.
3. L'application d'alice présente A : 401. Le serveur révoque la famille : B ne marche plus.
4. Le voleur présente B : 401.

Alice doit se reconnecter avec son mot de passe, que le voleur n'a pas. **Les autres familles du compte survivent** : la tablette d'alice reste connectée (`testOtherSessionsSurviveAReuse`).

Ce que la détection ne fait pas : elle ne sait pas **qui** est le voleur. Si le vrai client rafraîchit le premier, c'est le voleur qui présente un jeton dépensé, et le résultat est le même : toute la famille tombe. Elle ne révoque pas non plus les **JWT** déjà émis dans la famille : ils restent valables jusqu'à `exp`, 15 minutes au plus.

### La course entre deux rafraîchissements

Une application mobile peut envoyer deux rafraîchissements presque en même temps, avec le même jeton : deux écrans qui reçoivent une 401 au même instant, par exemple.

**Deux appels vraiment simultanés.** Les deux trouvent la ligne en base, les deux passent l'authentification. Puis chacun la supprime. La suppression de Gesdinet **compte les lignes supprimées** : PostgreSQL verrouille la ligne pour le premier `DELETE` ; le second attend, puis ne supprime **aucune ligne**. Gesdinet en conclut que ce jeton a été dépensé par un autre, et répond 401 `Jeton de rafraîchissement invalide.`. Un seul nouveau jeton est créé. Le perdant présentait un jeton qui était encore en base quand il l'a lu : ce n'est pas un rejeu, la famille reste.

```php
private function spend(string $presentedToken, RefreshTokenInterface $refreshToken): bool
{
    $this->spentTokens?->remember($presentedToken, $refreshToken);

    return 1 === $this->refreshTokenManager->delete($refreshToken);
}
```

C'est le code de Gesdinet 3.2.1, dans `AttachRefreshTokenOnSuccessListener`. **Aucun correctif n'a été nécessaire dans ce projet.** [RefreshTokenConcurrencyTest](../../tests/Api/RefreshTokenConcurrencyTest.php) le prouve de façon déterministe : le test tient lui-même le verrou de la ligne (`SELECT … FOR UPDATE`), lance deux rafraîchissements dans deux processus PHP, attend qu'ils soient bloqués tous les deux, puis libère le verrou. Résultat exigé : un 200, un 401, une seule ligne en base, et le jeton du gagnant qui marche encore. [verifier-postgresql.sh](../../tests/verifier-postgresql.sh) le vérifie aussi sur le vrai serveur, avec dix appels : voir [ci-cd.md](../ci-cd.md#le-contrôle-contre-postgresql).

**Deux appels décalés.** Si le second part **après** que le premier a fini, la ligne n'existe plus : le second présente un jeton dépensé. Pour le serveur, c'est une réutilisation, et **toute la famille est révoquée**, y compris le nouveau jeton que le premier appel vient de recevoir. Le serveur ne peut pas distinguer ce cas d'un vol. C'est à l'application de **sérialiser ses rafraîchissements** : un seul en cours à la fois, et les autres requêtes attendent son résultat.

### Une session sans fin

`ttl` vaut pour chaque jeton, pas pour la session. Chaque rafraîchissement repart pour 30 jours. Une application qui rafraîchit au moins une fois par mois **reste connectée indéfiniment**, sans jamais redemander le mot de passe.

Gesdinet 3.2 a deux options pour cela, aucune réglée dans ce projet :

- `max_session_lifetime` : une durée maximale pour toute la famille, à partir de la connexion (colonne `family_valid`) ;
- `single_use_ttl_update: false` (il vaut `true` par défaut) : le nouveau jeton expire quand l'ancien aurait expiré, et la session finit 30 jours après la connexion.

C'est une limite connue, voir [le README](../../README.md#limites-connues).

### Tenir la table propre

Les jetons expirés restent en base jusqu'à ce qu'on les supprime :

```bash
symfony console gesdinet:jwt:clear
```

En production, cette commande tourne régulièrement, par une tâche planifiée. `gesdinet:jwt:doctor` inspecte la configuration et signale les pièges courants. Sur ce projet, il signale une seule chose : aucun limiteur sur la route de rafraîchissement (`rate_limiter is disabled on the refresh endpoint`). C'est une limite connue : Gesdinet 3.2 a une option `rate_limiter` (clé `ip` ou `token`, avec un limiteur déclaré sous `framework.rate_limiter`) qui borne cette route ; elle existe, mais elle n'est pas configurée dans ce projet.

## À essayer

1. Connectez-vous, rafraîchissez deux fois de suite avec le **même** refresh token, et lisez les deux réponses.
2. Refaites l'essai, puis présentez le **nouveau** jeton : il a été révoqué avec sa famille.
3. Dans `psql`, regardez la table : `SELECT refresh_token, username, valid, family FROM refresh_tokens;`. Comparez avec le jeton reçu.
4. Connectez alice deux fois (deux familles), puis listez ses sessions : `symfony console gesdinet:jwt:sessions alice@example.com`.
5. Mettez `single_use: false`, puis lancez `symfony php bin/phpunit tests/Api/RefreshTokenTest.php` et lisez les tests qui échouent. Remettez `true`.
6. Lancez `symfony console gesdinet:jwt:doctor` et lisez ses remarques.

## Commandes officielles utilisées

```bash
composer require gesdinet/jwt-refresh-token-bundle
symfony console make:migration
symfony console gesdinet:jwt:clear
symfony console gesdinet:jwt:sessions <courriel>
symfony console gesdinet:jwt:revoke
symfony console gesdinet:jwt:doctor
```

La recette Flex de Gesdinet crée l'entité `RefreshToken` et sa configuration ; `make:migration` crée la table. Documentation officielle : [le README du bundle](https://github.com/markitosgv/JWTRefreshTokenBundle).

## À retenir

- Le refresh token est long, sans contenu, vérifié en base : il est révocable, le JWT ne l'est pas.
- La rotation (`single_use`) fait de chaque refresh token un jeton à usage unique.
- Un jeton dépensé qui revient révoque toute sa famille : la session tombe, les autres appareils restent.
- En base, seulement l'empreinte SHA-256 : une copie de la table ne permet pas de rafraîchir.
- Deux rafraîchissements simultanés : la base les départage, un seul réussit, sans correctif.
- Deux rafraîchissements décalés ressemblent à un vol : l'application doit les sérialiser.
- Sans `max_session_lifetime`, une session rafraîchie au moins tous les 30 jours ne finit jamais.
