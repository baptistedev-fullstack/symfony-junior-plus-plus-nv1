# 4. Le JWT avec LexikJWTAuthenticationBundle

## Ce que c'est

Un **JWT** (JSON Web Token, [RFC 7519](https://www.rfc-editor.org/rfc/rfc7519)) est un jeton signé : trois morceaux en Base64URL, séparés par des points. Le serveur le donne au client après la connexion. Le client le renvoie ensuite à chaque requête, dans l'en-tête `Authorization: Bearer <jeton>`. Le serveur vérifie la signature : si elle est bonne, le jeton vient bien de lui, et personne ne l'a modifié.

Voici un vrai JWT de ce projet, émis pour alice, découpé :

```text
eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9    en-tête
.eyJpYXQiOjE3OTc4OTcxMjQsImV4cCI6...    contenu (payload)
.kGs8gtoqNUfe13Ie0CNENBygcjQGnf6u...    signature
```

Décodés, l'en-tête et le contenu donnent :

```json
{"typ":"JWT","alg":"RS256"}
{"iat":1797897124,"exp":1797898024,"jti":"f44e7096755a12cf57937a7662f01b89","roles":["ROLE_USER"],"username":"alice@example.com"}
```

| Claim | Sens |
|---|---|
| `iat` | *Issued at* : l'heure d'émission, en secondes depuis 1970 |
| `exp` | *Expiration* : `iat` + 900, soit 15 minutes plus tard |
| `jti` | *JWT ID* : un identifiant unique, qui sert à la liste de blocage, voir [la fiche 6](06-deconnexion-et-revocation.md) |
| `roles` | Les rôles au moment de l'émission, **à titre d'information** |
| `username` | L'identifiant du compte : son courriel |

**Le contenu n'est pas chiffré**, seulement signé. N'importe qui peut le lire en décodant le Base64URL. On n'y met jamais rien de secret.

[LexikJWTAuthenticationBundle](https://github.com/lexik/LexikJWTAuthenticationBundle) est le bundle qui émet et vérifie ces jetons dans Symfony.

## Pourquoi ça existe

En Junior-Nv5, l'API de bibliothèque était protégée par un seul jeton d'écriture, le même pour tout le monde, comparé en temps constant. Il disait « ce client a le droit d'écrire », pas « ce client est alice ».

Ici, chaque compte a son identité : alice a ses favoris, l'administrateur gère le catalogue. Une application mobile n'a pas de session de navigateur, et le serveur ne veut garder aucune session en mémoire : chaque requête doit porter elle-même la preuve de qui l'envoie. Le JWT est cette preuve. Il est vérifié par la seule signature, sans table de sessions à interroger.

Sa durée est courte, 15 minutes : un JWT volé ne sert pas longtemps. Pour ne pas redemander le mot de passe toutes les 15 minutes, un second jeton, le refresh token, permet d'en obtenir un nouveau : voir [la fiche 5](05-refresh-token-et-rotation.md).

## Où le voir dans ce projet

- [config/packages/lexik_jwt_authentication.yaml](../../config/packages/lexik_jwt_authentication.yaml) : les clés, la durée, la liste de blocage.
- [config/packages/security.yaml](../../config/packages/security.yaml) : le pare-feu `login` (connexion et limiteur), le pare-feu `api` (JWT, rafraîchissement, déconnexion).
- [config/routes/auth.yaml](../../config/routes/auth.yaml) : les routes, sans contrôleur.
- [.env](../../.env) : les chemins des clés et la phrase de passe de développement.
- [src/Security/ProblemJsonAuthenticationSubscriber.php](../../src/Security/ProblemJsonAuthenticationSubscriber.php) : les 401 et la 429 en français.
- [src/Controller/MeController.php](../../src/Controller/MeController.php) : `GET /api/me`.
- [tests/Api/LoginTest.php](../../tests/Api/LoginTest.php), [tests/Api/LoginThrottlingTest.php](../../tests/Api/LoginThrottlingTest.php) et [tests/Api/LogoutTest.php](../../tests/Api/LogoutTest.php) : connexion, JWT absent, expiré, modifié, limiteur, rôles relus.

## Comment lire ce code

### Les clés : RS256

```yaml
lexik_jwt_authentication:
    secret_key: '%env(resolve:JWT_SECRET_KEY)%'
    public_key: '%env(resolve:JWT_PUBLIC_KEY)%'
    pass_phrase: '%env(JWT_PASSPHRASE)%'
    token_ttl: 900
```

`RS256` est une signature **RSA** : une paire de clés. La **clé privée** (`config/jwt/private.pem`) signe ; seule l'API la connaît. La **clé publique** (`config/jwt/public.pem`) vérifie ; on peut la donner à un autre service qui voudrait vérifier les JWT sans pouvoir en émettre. La clé privée est chiffrée par `JWT_PASSPHRASE`.

```bash
symfony console lexik:jwt:generate-keypair --skip-if-exists
```

La commande crée la paire. `--skip-if-exists` garde celle qui existe : sans cette option, relancer la commande refuse ; avec `--overwrite`, elle remplace les clés, et **tous les JWT déjà émis deviennent invalides**. Les clés ne sont jamais versionnées ([.gitignore](../../.gitignore)) ni copiées dans l'image ([.dockerignore](../../.dockerignore)) : chaque machine crée les siennes. Dans Docker, l'entrée du conteneur s'en charge : voir [docker.md](../docker.md#lentrée-du-conteneur).

`lexik:jwt:check-config` répond « OK » même quand les fichiers de clés n'existent pas : il ne vérifie que la configuration. C'est pourquoi l'entrée du conteneur a son propre contrôle, [verifier-cles-jwt.php](../../docker/verifier-cles-jwt.php).

### Deux pare-feux

```yaml
login:
    pattern: ^/api/auth/login$
    stateless: true
    json_login:
        check_path: /api/auth/login
        username_path: email
        password_path: password
        success_handler: lexik_jwt_authentication.handler.authentication_success
        failure_handler: lexik_jwt_authentication.handler.authentication_failure
    login_throttling:
        max_attempts: 5
        interval: '1 minute'
        lock_factory: lock.factory
api:
    pattern: ^/api
    stateless: true
    entry_point: jwt
    jwt:
        authenticator: App\Security\LogoutTolerantJwtAuthenticator
    refresh_jwt:
        check_path: /api/auth/refresh
    logout:
        path: api_auth_logout
```

Un **pare-feu** est la partie de la sécurité de Symfony qui authentifie les requêtes d'un groupe d'adresses. Symfony prend **le premier** dont le `pattern` correspond. `login` est déclaré avant `api`, qu'il recouvre : la connexion passe par `login`, tout le reste de `/api` par `api`.

- **`stateless: true`** : aucune session. Le compte est retrouvé à chaque requête, à partir du jeton.
- **`json_login`** lit `{"email": "...", "password": "..."}` sur `POST /api/auth/login`, vérifie le mot de passe, puis passe la main au `success_handler` de Lexik, qui émet le JWT. Il n'y a **aucun contrôleur** : le pare-feu répond avant. La route de [auth.yaml](../../config/routes/auth.yaml) doit tout de même exister : sans elle, le routeur répondrait 404 avant le pare-feu.
- **`jwt`** vérifie le JWT de chaque requête : signature, expiration, liste de blocage, puis le compte en base.
- **`refresh_jwt`** et **`logout`** sont les fiches [5](05-refresh-token-et-rotation.md) et [6](06-deconnexion-et-revocation.md).

**Pourquoi un pare-feu à part pour la connexion ?** `login_throttling` compte les échecs de **tous** les authentificateurs du pare-feu où il est posé. Posé sur `api`, il comptait aussi un JWT expiré ou un refresh token refusé : une application qui retente un rafraîchissement aurait bloqué la connexion du compte. Dans son propre pare-feu, il ne voit que `json_login`. [LoginThrottlingTest](../../tests/Api/LoginThrottlingTest.php) le vérifie dans `testRefusedAccessTokensDoNotCountAsLoginAttempts` et `testRefusedRefreshesDoNotCountAsLoginAttempts`.

La réponse de connexion :

```json
{"token":"eyJ0eXAiOiJKV1Qi…","refresh_token":"8c82f61cd4423120…","refresh_token_expiration":1800489124}
```

`token` est le JWT. `refresh_token` et `refresh_token_expiration` (dans 30 jours, en secondes depuis 1970) viennent de Gesdinet, voir [la fiche 5](05-refresh-token-et-rotation.md).

### Le limiteur de connexion

`login_throttling` utilise le composant **RateLimiter** de Symfony. Il pose deux limites, par fenêtre glissante d'une minute :

| Limite | Valeur | Contre quoi |
|---|---|---|
| Par courriel **et** adresse IP | 5 tentatives | Deviner le mot de passe d'un compte |
| Par adresse IP, tous courriels confondus | 25 (5 fois `max_attempts`) | Essayer un mot de passe courant sur beaucoup de comptes |

Une connexion réussie remet à zéro le compteur du courriel. Au-delà de la limite, la réponse est une 429, en `problem+json`, avec l'en-tête `Retry-After` en secondes :

```text
HTTP/1.1 429 Too Many Requests
Content-Type: application/problem+json
Retry-After: 59

{"type":"/errors/429","title":"Trop de requêtes","status":429,"detail":"Trop de tentatives de connexion. Réessayez dans une minute."}
```

Symfony ne donne qu'un délai en minutes, arrondi. Le nombre exact de secondes vient de l'événement `RateLimitExceededEvent`, que [ProblemJsonAuthenticationSubscriber](../../src/Security/ProblemJsonAuthenticationSubscriber.php) écoute et arrondit au-dessus : un client qui attend ce délai n'est pas refusé.

Les compteurs vivent dans `cache.rate_limiter`, un cache sur fichiers. **`lock_factory`** entoure leur lecture et leur écriture d'un verrou ; [lock.yaml](../../config/packages/lock.yaml) le met dans PostgreSQL (`pg_advisory_lock`), partagé par tous les processus qui parlent à la même base.

Trois limites de ce limiteur :

- **La fenêtre de « peek ».** Sur un pare-feu sans état, Symfony 8.2 ne consomme pas de jeton tant que la fenêtre est intacte : il la regarde (*peek*), vérifie le mot de passe, et ne compte la tentative qu'en cas d'échec. Une rafale de tentatives simultanées, envoyées dans une fenêtre intacte, passe donc entière à la vérification du mot de passe avant que le premier échec soit compté. Le verrou ne protège que le compteur. Une vraie protection contre les rafales se met **devant l'application**, dans le proxy ou le répartiteur de charge.
- **La limite par IP et le NAT.** Derrière un même routeur (une entreprise, un réseau mobile qui partage ses adresses), beaucoup d'utilisateurs ont la même IP publique. 25 échecs par minute de quelques-uns bloquent la connexion de tous. Derrière un proxy, l'IP vue est celle du proxy, sauf si `framework.trusted_proxies` est réglé.
- **Les compteurs sont locaux au serveur.** `cache.rate_limiter` est un dossier de `var/cache` : avec deux serveurs, chacun compte de son côté. Il faut un cache partagé (Redis, par exemple) en production.

### Ce qui reste dans le jeton, et ce qui est relu

Le JWT contient l'identité (`username`) et l'expiration (`exp`). Il contient aussi les rôles, mais **ils ne servent pas aux contrôles d'accès**. À chaque requête, l'authentificateur de Lexik :

1. vérifie la signature et `exp` ;
2. regarde si le `jti` est dans la liste de blocage ;
3. **relit le compte en base**, par le fournisseur d'utilisateurs `app_user_provider`, à partir de `username` ;
4. construit le jeton de sécurité de Symfony avec **les rôles du compte relu**.

Deux conséquences, vérifiées par [LogoutTest](../../tests/Api/LogoutTest.php) :

| Situation | Effet | Test |
|---|---|---|
| Un administrateur perd `ROLE_ADMIN` en base | **À la requête suivante**, son JWT encore valide ne donne plus que `ROLE_USER` : le claim `roles` dit encore `ROLE_ADMIN`, mais `/api/me` répond `["ROLE_USER"]` | `testDemotedAdminLosesRolesImmediately` |
| Un compte est supprimé | Son JWT, bien signé et pas expiré, est **refusé tout de suite** : 401 `Jeton d'accès invalide.` | `testDeletedUserTokenIsRefused` |

C'est le comportement par défaut de Lexik avec un fournisseur d'utilisateurs Doctrine. Le prix : une requête SQL par appel. Un JWT « vraiment sans état » utiliserait le fournisseur `lexik_jwt` de Lexik, qui construit le compte à partir du contenu du jeton, sans base : plus rapide, mais un rôle retiré resterait valable jusqu'à `exp`, 15 minutes plus tard.

[MeController](../../src/Controller/MeController.php) rend les rôles du **jeton de sécurité** (`$security->getToken()->getRoleNames()`), ceux-là mêmes que `is_granted()` consulte : `/api/me` dit ce que le serveur voit, pas ce que dit le JWT.

Ce que la relecture ne couvre pas : changer le **mot de passe** n'invalide pas un JWT déjà émis. Il reste valable jusqu'à `exp`, et les refresh tokens du compte restent utilisables. Voir [la fiche 6](06-deconnexion-et-revocation.md#ce-qui-reste-possible-après-une-déconnexion).

### Les 401 en `problem+json`

Lexik et Gesdinet répondent par défaut `{"code": 401, "message": "Invalid JWT Token"}`, en `application/json`. Chacune de leurs réponses passe par un événement ; [ProblemJsonAuthenticationSubscriber](../../src/Security/ProblemJsonAuthenticationSubscriber.php) la remplace par une erreur au format du reste de l'API.

| Événement | Cas | `detail` | `WWW-Authenticate` |
|---|---|---|---|
| `lexik_jwt_authentication.on_authentication_failure` | Mauvais mot de passe, ou courriel inconnu | `Identifiants invalides.` | `Bearer` |
| La même, avec `TooManyLoginAttemptsAuthenticationException` | Trop de tentatives | 429, voir plus haut | |
| `lexik_jwt_authentication.on_jwt_not_found` | Pas de JWT sur une route qui en exige un | `Jeton d'accès requis.` | `Bearer` |
| `lexik_jwt_authentication.on_jwt_invalid` | Signature fausse, jeton illisible, bloqué, ou compte supprimé | `Jeton d'accès invalide.` | `Bearer error="invalid_token"` |
| `lexik_jwt_authentication.on_jwt_expired` | `exp` dépassé | `Jeton d'accès expiré.` | `Bearer error="invalid_token"` |
| `gesdinet.refresh_token_failure` | Refresh token absent, ou refusé | `Jeton de rafraîchissement manquant.` ou `invalide.` | `Bearer` |

Le `title` est `Authentification requise`. L'en-tête `WWW-Authenticate` est exigé par HTTP pour une 401 ([RFC 9110](https://www.rfc-editor.org/rfc/rfc9110#name-401-unauthorized)) ; `error="invalid_token"` ([RFC 6750](https://www.rfc-editor.org/rfc/rfc6750#section-3.1)) dit au client que le jeton présenté ne va pas, et qu'il doit en obtenir un autre.

**Un mauvais mot de passe et un courriel inconnu donnent la même réponse.** Sinon, l'API dirait à un inconnu quels courriels ont un compte. `testUnknownEmailGivesTheSameAnswer` le vérifie. C'est le même statut et le même corps : le temps de réponse n'est ni égalisé ni mesuré dans ce projet, et un attaquant patient pourrait en tirer une différence.

### Tester l'expiration

Lexik lit l'heure par `time()`, sans horloge à remplacer : on ne peut pas « avancer le temps » de 15 minutes dans un test. [LoginTest](../../tests/Api/LoginTest.php) émet donc un JWT **dans le passé** :

```php
$issuedAt = time() - 901;
$jwt = static::getContainer()->get(JWTTokenManagerInterface::class)
    ->createFromPayload($this->user('alice@example.com'), ['iat' => $issuedAt, 'exp' => $issuedAt + 900]);
```

Il a la durée de vie configurée, et il a expiré depuis une seconde : cela revient à attendre 901 secondes après son émission. `testTamperedTokenIs401` change un caractère de la signature : 401 `Jeton d'accès invalide.`.

## À essayer

1. Connectez-vous, gardez le JWT, et décodez son contenu :

   ```bash
   JWT=$(curl -s -X POST http://localhost:8080/api/auth/login -H 'Content-Type: application/json' \
     -d '{"email":"alice@example.com","password":"motdepasse"}' | jq -r .token)
   echo "$JWT" | cut -d. -f2 | tr '_-' '/+' | base64 -d 2>/dev/null; echo
   ```

2. Appelez `/api/me` avec ce JWT, puis sans, puis avec un caractère changé à la fin. Comparez les trois `detail`.
3. Connectez-vous six fois de suite en `bob@example.com` avec un mauvais mot de passe. Lisez la sixième réponse et son `Retry-After`. Attendez une minute avant de reconnecter bob.
4. Connectez-vous en administrateur, puis, dans `psql`, retirez-lui son rôle : `UPDATE "user" SET roles = '[]' WHERE email = 'admin@example.com';`. Rappelez `/api/me` avec le même JWT. Remettez `'["ROLE_ADMIN"]'`.
5. Lancez `symfony console debug:event-dispatcher lexik_jwt_authentication.on_jwt_invalid` : on y voit l'écouteur du projet.
6. Lisez la configuration complète de Lexik : `symfony console config:dump-reference lexik_jwt_authentication`.

## Commandes officielles utilisées

```bash
composer require lexik/jwt-authentication-bundle
symfony console lexik:jwt:generate-keypair --skip-if-exists
symfony console lexik:jwt:check-config
symfony console debug:firewall
symfony console debug:event-dispatcher
```

Documentation officielle : [LexikJWTAuthenticationBundle](https://github.com/lexik/LexikJWTAuthenticationBundle/blob/3.x/Resources/doc/index.rst), [json_login](https://symfony.com/doc/8.2/security.html#json-login) et [la limitation des connexions](https://symfony.com/doc/8.2/security.html#limiting-login-attempts).

## À retenir

- Un JWT est signé, pas chiffré : son contenu se lit, on n'y met rien de secret.
- RS256 : la clé privée signe, la clé publique vérifie ; les clés ne sont jamais versionnées ni dans l'image.
- La connexion a son pare-feu, pour que le limiteur ne compte qu'elle.
- Le limiteur pose 5 tentatives par courriel et IP, 25 par IP ; une rafale se bloque devant l'application.
- Les rôles et l'existence du compte sont relus en base à chaque requête : le claim `roles` n'est qu'informatif.
- Chaque 401 dit en français ce qui ne va pas, en `problem+json`, avec `WWW-Authenticate`.
