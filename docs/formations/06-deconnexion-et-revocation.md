# 6. Déconnexion et révocation

## Ce que c'est

Se déconnecter, dans une API à jetons, c'est rendre ses jetons inutilisables **côté serveur**. Effacer les jetons du téléphone ne suffit pas : une copie volée marcherait encore.

```bash
curl -X POST http://localhost:8080/api/auth/logout \
  -H "Authorization: Bearer $JWT" -H 'Content-Type: application/json' \
  -d '{"refresh_token":"a8149257bdbb4067…"}'
```

```text
HTTP/1.1 204 No Content
```

Cette requête fait deux choses :

| Jeton | Ce que la déconnexion en fait | Effet |
|---|---|---|
| Le refresh token du corps | Sa ligne est **supprimée** | Il ne permet plus de rafraîchir : 401 `Jeton de rafraîchissement invalide.` |
| Le JWT de l'en-tête | Son `jti` est mis dans la **liste de blocage** jusqu'à son `exp` | Il ne permet plus d'appeler l'API : 401 `Jeton d'accès invalide.` |

**Révoquer** veut dire invalider un jeton avant sa date d'expiration.

## Pourquoi ça existe

Un refresh token se révoque facilement : il est vérifié en base, on supprime la ligne. Un JWT, non : il est vérifié par sa seule signature, sans base. Sans rien de plus, un JWT reste valable jusqu'à son `exp`, 15 minutes après son émission, même après la déconnexion. Pour une application qu'on prête, ou un téléphone perdu, ces 15 minutes comptent.

La **liste de blocage** (*blocklist*) comble ce trou : une liste des JWT révoqués, consultée à chaque requête. Elle reste petite : chaque entrée disparaît à l'expiration du JWT, puisqu'après, la signature seule suffit à le refuser.

## Où le voir dans ce projet

- [config/packages/security.yaml](../../config/packages/security.yaml) : `logout` dans le pare-feu `api`.
- [config/packages/lexik_jwt_authentication.yaml](../../config/packages/lexik_jwt_authentication.yaml) : `blocklist_token`.
- [config/routes/auth.yaml](../../config/routes/auth.yaml) : la route `api_auth_logout`, en `POST` seulement.
- [src/Security/LogoutTolerantJwtAuthenticator.php](../../src/Security/LogoutTolerantJwtAuthenticator.php) : la déconnexion ne dépend pas de la validité du JWT.
- [src/Security/LogoutReuseDetectionListener.php](../../src/Security/LogoutReuseDetectionListener.php) : un refresh token déjà échangé révoque sa famille.
- [src/Security/ProblemJsonAuthenticationSubscriber.php](../../src/Security/ProblemJsonAuthenticationSubscriber.php) : 204 et 400.
- [tests/Api/LogoutTest.php](../../tests/Api/LogoutTest.php) : chaque cas.

## Comment lire ce code

### Ce qui se passe à `POST /api/auth/logout`

La déconnexion n'a pas de contrôleur. Le pare-feu `api` reconnaît la route `api_auth_logout`, et déclenche l'événement `LogoutEvent`. Plusieurs écouteurs y répondent, dans l'ordre de leur priorité :

| Priorité | Écouteur | Ce qu'il fait |
|---|---|---|
| 8 | [LogoutReuseDetectionListener](../../src/Security/LogoutReuseDetectionListener.php) (projet) | Si le refresh token présenté a **déjà été échangé**, révoque sa famille |
| 0 | `LogoutEventListener` (Gesdinet) | Supprime la ligne du refresh token ; répond 200, ou 400 si le corps n'en a pas |
| 0 | `BlockJWTListener` (Lexik) | Met le JWT de l'en-tête dans la liste de blocage |
| −64 | [ProblemJsonAuthenticationSubscriber](../../src/Security/ProblemJsonAuthenticationSubscriber.php) (projet) | Transforme le 200 de Gesdinet en **204**, et son 400 en `problem+json` |

| Requête | Réponse |
|---|---|
| Refresh token valide | 204, sans corps |
| Refresh token inconnu, expiré ou déjà révoqué | 204 aussi |
| Pas de refresh token | 400 `Jeton de rafraîchissement manquant.` |
| `GET /api/auth/logout` | 405, avec `Allow: POST` |

**Un jeton inconnu donne aussi 204.** La déconnexion est **idempotente** : la répéter réussit encore, ce qui arrange une application qui la renvoie après une coupure de réseau. Et un client n'apprend rien sur un jeton qui n'est pas le sien.

La route est déclarée en `POST` seulement, dans [auth.yaml](../../config/routes/auth.yaml), et `logout.path` reprend son **nom**, `api_auth_logout`. Avec un chemin (`path: /api/auth/logout`), Symfony déclarerait lui-même une route qui accepte toutes les méthodes : un simple lien `GET`, ou une image dans une page, déconnecterait l'utilisateur.

### La liste de blocage de Lexik

```yaml
lexik_jwt_authentication:
    blocklist_token:
        enabled: true
        cache: cache.app
```

Avec cette option, Lexik ajoute un claim `jti` à chaque JWT. À la déconnexion, `BlockJWTListener` lit le JWT de l'en-tête `Authorization`, et range son `jti` dans `cache.app`, avec une durée de vie qui finit à son `exp`. À chaque requête, l'authentificateur JWT regarde si le `jti` y est : si oui, 401 `Jeton d'accès invalide.`. `testLogoutBlocksTheAccessToken` le vérifie.

**`cache.app` doit être partagé entre les serveurs en production.** Ici, c'est un cache sur fichiers, dans `var/cache` : avec deux serveurs, un JWT bloqué sur l'un serait encore accepté par l'autre. Il faut un cache commun, comme Redis. Le registre des refresh tokens dépensés ([la fiche 5](05-refresh-token-et-rotation.md#la-détection-de-réutilisation)) est dans le même cache, pour la même raison.

**Pourquoi pas l'option de Gesdinet ?** Gesdinet 3.2 a son propre mécanisme, `block_jwts_on_revocation` : il refuse les JWT émis avant la révocation d'une famille. Essayé dans ce projet, **il ne bloque rien à la déconnexion** : la déconnexion supprime le refresh token, mais ne marque pas la famille comme révoquée, et le JWT reste accepté. La liste de blocage de Lexik vise justement le JWT présenté.

### Une déconnexion qui marche avec un JWT expiré

Sans précaution, la déconnexion passerait d'abord par l'authentificateur JWT, comme toute requête du pare-feu `api`. Un JWT expiré ou modifié dans l'en-tête donnerait une 401 **avant** les écouteurs de déconnexion : le refresh token ne serait pas révoqué. Or c'est justement après 15 minutes d'inactivité, JWT expiré, qu'on se déconnecte.

[LogoutTolerantJwtAuthenticator](../../src/Security/LogoutTolerantJwtAuthenticator.php) hérite de l'authentificateur de Lexik et ne change qu'une chose :

```php
public function supports(Request $request): bool
{
    return self::LOGOUT_ROUTE !== $request->attributes->get('_route') && true === parent::supports($request);
}
```

Sur la route de déconnexion, il ne s'occupe pas de la requête. Le refresh token est révoqué quel que soit l'état du JWT. `BlockJWTListener` lit le JWT lui-même : il bloque un JWT encore valide, et ignore un JWT illisible ou expiré, qui ne sert de toute façon plus à rien. `testLogoutWithAnExpiredAccessTokenStillRevokesTheRefreshToken` et `testLogoutWithATamperedAccessTokenStillRevokesTheRefreshToken` le vérifient.

Le service est déclaré dans [services.yaml](../../config/services.yaml) comme **enfant** du service de Lexik (`parent:`) : il reçoit les mêmes arguments, et Lexik y ajoute le fournisseur d'utilisateurs du pare-feu.

**Ce que cela change.** La déconnexion n'est plus authentifiée. Le contrôle de Gesdinet « le refresh token appartient au compte connecté » ne s'applique donc plus : quiconque détient un refresh token peut le révoquer. Ce n'est pas un risque nouveau : détenir le jeton suffit déjà à s'en servir.

### Un jeton déjà échangé, présenté à la déconnexion

Gesdinet ne fait la détection de réutilisation qu'**au rafraîchissement**. À la déconnexion, un refresh token déjà échangé est seulement « inconnu » : 204, et la famille qui en descend survit. Or c'est le même signal : si l'application présente un jeton qu'elle a déjà échangé, quelqu'un d'autre a pu l'échanger avant elle.

[LogoutReuseDetectionListener](../../src/Security/LogoutReuseDetectionListener.php) applique la même règle à la déconnexion : jeton absent de la base, mais présent dans le registre des jetons dépensés, donc toute sa famille est révoquée, et l'événement `gesdinet.refresh_token_reuse_detected` est envoyé. `testLogoutWithASpentRefreshTokenRevokesTheFamily` le vérifie.

Le détecteur de Gesdinet, `RefreshTokenReuseDetector`, est marqué `@internal` : il n'est pas fait pour être appelé d'ailleurs, et peut changer à toute version. L'écouteur **recopie** donc sa méthode `revokeTheChain()`, en quelques lignes. **Cette copie est à relire à chaque mise à jour de Gesdinet.** L'écouteur dépend aussi du service du registre, qui n'existe que si `reuse_detection` est activé : désactiver l'option sans retirer la classe empêche le conteneur de compiler.

### Révoquer depuis la console

Un administrateur peut couper une session sans le téléphone de l'utilisateur :

```bash
symfony console gesdinet:jwt:sessions alice@example.com
symfony console gesdinet:jwt:sessions alice@example.com --end=<famille>
symfony console gesdinet:jwt:revoke --family=<famille>
```

La première liste les sessions (familles) d'alice ; la deuxième en termine une ; la troisième révoque une famille directement. Ces commandes ne touchent que les refresh tokens : les JWT déjà émis restent valables jusqu'à leur `exp`.

### Ce qui reste possible après une déconnexion

| Cas | Reste valable | Combien de temps |
|---|---|---|
| Déconnexion sans en-tête `Authorization` | Le JWT de la session, qui n'a pas été présenté | Jusqu'à `exp`, 15 minutes au plus |
| Plusieurs JWT émis dans la session (après des rafraîchissements) | Ceux qui ne sont pas présentés à la déconnexion | Jusqu'à leur `exp` |
| Changement de mot de passe | Tous les jetons du compte : rien ne les révoque | JWT : 15 minutes ; refresh tokens : jusqu'à leur révocation |
| Famille révoquée par la détection de réutilisation | Les JWT de la famille | Jusqu'à leur `exp` |
| Une autre session du même compte | Tout : c'est voulu, `testLogoutOfAnotherDeviceKeepsThisOne` | |

Un **compte supprimé** n'est pas dans ce tableau : ses JWT sont refusés tout de suite, et ses refresh tokens aussi, parce que le compte est relu à chaque requête. Voir [la fiche 4](04-jwt-avec-lexik.md#ce-qui-reste-dans-le-jeton-et-ce-qui-est-relu).

Révoquer tous les jetons d'un compte (« se déconnecter de tous les appareils ») demanderait de supprimer toutes ses lignes de `refresh_tokens` et de refuser les JWT émis avant cette heure. Ce projet ne le fait pas.

## À essayer

1. Connectez-vous, déconnectez-vous avec le JWT et le refresh token, puis rappelez `/api/me` avec le même JWT, et rafraîchissez avec le même refresh token.
2. Déconnectez-vous **sans** l'en-tête `Authorization` : `/api/me` marche encore avec le JWT, jusqu'à son `exp`.
3. Déconnectez-vous deux fois de suite avec le même refresh token : deux 204.
4. Déconnectez-vous sans corps : `curl -i -X POST http://localhost:8080/api/auth/logout`. Lisez la 400.
5. Connectez alice sur deux « appareils » (deux connexions), déconnectez le premier : le second rafraîchit encore.
6. Mettez `blocklist_token.enabled: false`, lancez `symfony php bin/phpunit tests/Api/LogoutTest.php`, et lisez le test qui échoue. Remettez `true`.

## Commandes officielles utilisées

```bash
symfony console debug:event-dispatcher "Symfony\Component\Security\Http\Event\LogoutEvent" --dispatcher=security.event_dispatcher.api
symfony console gesdinet:jwt:sessions alice@example.com
symfony console gesdinet:jwt:revoke
symfony console cache:pool:clear cache.app
```

La première affiche les écouteurs de la déconnexion du pare-feu `api`, avec leur priorité. La dernière vide `cache.app` : liste de blocage et registre des jetons dépensés compris. Documentation officielle : [la liste de blocage de Lexik](https://github.com/lexik/LexikJWTAuthenticationBundle/blob/3.x/Resources/doc/11-invalidate-token.rst), [la déconnexion dans Symfony](https://symfony.com/doc/8.2/security.html#logging-out).

## À retenir

- Se déconnecter, c'est supprimer le refresh token en base et bloquer le JWT présenté.
- La liste de blocage de Lexik retient le `jti` jusqu'à `exp` ; elle doit être partagée entre serveurs.
- La déconnexion marche avec un JWT expiré ou modifié : c'est le refresh token qui prouve la session.
- Un refresh token déjà échangé, présenté à la déconnexion, révoque sa famille ; le code est une copie d'une méthode interne de Gesdinet, à relire à chaque mise à jour.
- La déconnexion est idempotente : un jeton inconnu donne 204.
- Ce qui n'est pas présenté reste valable jusqu'à `exp` : 15 minutes au plus pour un JWT.
