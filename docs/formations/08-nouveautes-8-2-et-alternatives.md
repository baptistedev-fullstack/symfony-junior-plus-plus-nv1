# 8. Nouveautés de Symfony 8.2, alternatives, et la suite

## Ce que c'est

Cette fiche regroupe ce qui n'est pas au cœur du niveau, mais aide à situer ses choix :

- deux nouveautés de Symfony 8.2 liées à la sécurité, **expliquées mais pas utilisées**, et pourquoi ;
- la publication de l'image sur GHCR, première étape vers le déploiement ;
- ce que le niveau suivant, Junior++Nv2, apportera.

## Pourquoi ça existe

Une nouveauté n'est pas une raison de s'en servir. Savoir **pourquoi on ne l'utilise pas** est aussi utile que savoir s'en servir : c'est ce qui permet de la reconnaître le jour où elle répond à un vrai besoin.

## Où le voir dans ce projet

- [config/packages/security.yaml](../../config/packages/security.yaml) : deux pare-feux choisis par leur `pattern`, sans `#[Route(firewall:)]`.
- [src/Controller/MeController.php](../../src/Controller/MeController.php) : la seule route écrite à la main, sous `/api`.
- [.github/workflows/ci.yml](../../.github/workflows/ci.yml) : le job `publish`.
- [Dockerfile](../../Dockerfile) : les labels de l'image publiée.

## Comment lire ce code

### `#[Route(firewall:)]` et pourquoi il ne sert pas ici

Jusqu'ici, Symfony choisit le pare-feu d'une requête par son **adresse** : le premier pare-feu dont le `pattern` correspond. Symfony 8.2 ajoute une seconde façon : la route **nomme** son pare-feu.

```php
#[Route('/webhook/stripe', name: 'webhook_stripe', firewall: 'webhook')]
public function stripe(): Response
```

L'option pose le défaut de route `_firewall`. La `FirewallMap` de Symfony le lit, et prend le pare-feu de ce nom, sans regarder les `pattern`. Si aucun pare-feu ne porte ce nom, Symfony lève une erreur plutôt que de retomber sur un autre pare-feu en silence.

C'est utile quand l'adresse ne suffit pas à choisir : une route isolée au milieu d'un groupe qui a un autre pare-feu, ou un pare-feu dont le `pattern` deviendrait une expression régulière illisible.

**Ici, l'adresse suffit.** Toutes les routes de l'API sont sous `/api`. La connexion a son pare-feu, `login`, avec un `pattern` exact (`^/api/auth/login$`) déclaré avant `api`. Les trois routes d'authentification n'ont même pas de contrôleur où poser l'attribut : elles sont dans [auth.yaml](../../config/routes/auth.yaml), et les routes d'API Platform sont générées. Ajouter `firewall:` à `MeController` ne changerait rien, et cacherait la règle dans un fichier PHP au lieu de `security.yaml`, où on la cherche.

### `oidc_login` comparé au JWT maison

Symfony 8.2 ajoute un authentificateur **`oidc_login`** : la connexion par **OpenID Connect** (OIDC), auprès d'un fournisseur d'identité externe (Keycloak, Google, Microsoft Entra ID, Auth0…). C'est le bouton « Se connecter avec… ».

Le flux est celui d'un **site web** :

1. l'utilisateur est **redirigé** vers la page de connexion du fournisseur ;
2. il s'y connecte, et le fournisseur le **renvoie** sur l'application avec un code ;
3. Symfony échange ce code contre un jeton d'identité, le vérifie, et ouvre une **session**.

Les protections du flux (`state`, `nonce`, le vérificateur PKCE) sont gardées **en session** entre l'aller et le retour. Le pare-feu ne peut donc pas être `stateless`. L'authentificateur exige aussi deux paquets : `symfony/http-client` (ici installé en dépendance de développement seulement, pour les tests) et `web-token/jwt-library`.

| | Le JWT de ce projet | `oidc_login` |
|---|---|---|
| Qui vérifie le mot de passe | L'API, avec la table `user` | Le fournisseur d'identité |
| Le client | Une application mobile, qui envoie un JSON | Un navigateur, qui suit des redirections |
| L'état sur le serveur | Aucun : pare-feu `stateless` | Une session |
| Ce qui circule ensuite | `Authorization: Bearer <JWT>` | Un cookie de session |
| Les comptes | Créés dans l'API (ici, par les fixtures) | Ceux du fournisseur |
| Mot de passe oublié, double facteur | À écrire | Fournis par le fournisseur |

**Pour une API appelée par une application mobile, `oidc_login` ne convient pas** : il n'y a ni navigateur ni session côté API. Si ce projet déléguait la connexion à un fournisseur OIDC, l'application mobile ferait elle-même le flux (avec PKCE, comme un client public), et enverrait à l'API le **jeton d'accès** reçu du fournisseur. Côté Symfony, ce serait l'authentificateur **`access_token`**, avec son gestionnaire `oidc`, qui vérifie la signature du jeton avec les clés publiques du fournisseur. Lexik et Gesdinet disparaîtraient : c'est le fournisseur qui émet et renouvelle les jetons.

Ce projet garde son JWT maison parce que le but du niveau est de comprendre ce qu'un fournisseur ferait à sa place : émettre, vérifier, renouveler, révoquer.

### Publier l'image sur GHCR

C'est la première fois qu'un niveau **publie** quelque chose. Après chaque fusion sur `main`, le job `publish` de la CI envoie l'image sur **GHCR** (GitHub Container Registry), le registre d'images de GitHub :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv1:dev
```

Ce qui est montré ici :

- un job qui ne tourne qu'après les contrôles (`needs:`), et seulement sur `main` (`if:`) ;
- un droit d'écriture (`packages: write`) donné **à ce seul job**, avec le jeton temporaire de GitHub, sans secret à créer ;
- deux étiquettes, `dev` et `sha-<commit>`, et **pas `latest`** ;
- les labels OCI, qui relient l'image à son dépôt et à son commit ;
- une image qui tourne **sans `root`**, et qui refuse de démarrer en production avec les secrets du dépôt.

Ce qui manque encore : l'image n'est **pas une image de production**, et `publish` reconstruit l'image au lieu de pousser celle qui a été testée. Le détail est dans [ci-cd.md](../ci-cd.md#le-job-publish) et [docker.md](../docker.md#une-image-de-formation-pas-de-production). L'image de production, construite en plusieurs étapes, arrive en Junior++Nv5.

### La suite : Junior++Nv2

Le prochain niveau, `symfony-junior-plus-plus-nv2`, change de sens : l'API n'est plus seulement appelée, elle **appelle** d'autres API. Le projet sera un **agrégateur météo**, qui interroge plusieurs services externes et combine leurs réponses.

| Notion | Ce qu'elle apportera |
|---|---|
| Le composant **HttpClient** | Appeler une API externe, et lancer plusieurs requêtes **en parallèle** |
| Le **cache à étiquettes** | Garder les réponses, et les invalider par groupe |
| Le **RateLimiter**, côté sortant et côté entrant | Ne pas dépasser le quota d'un service ; limiter ses propres clients, avec `#[RateLimit(exposeHeaders: true)]` |
| Les **nouvelles tentatives** | Rejouer une requête qui a échoué, sans insister sur une erreur définitive |
| La **réponse dégradée** | Répondre avec ce qu'on a quand un service ne répond pas |
| `CachePolicy` | Nouveau dans HttpClient 8.2 : décider, réponse par réponse, comment `CachingHttpClient` la garde (durée, étiquettes) |
| `RecorderHttpClient` | Nouveau dans HttpClient 8.2 : enregistrer les échanges HTTP dans un fichier HAR et les rejouer, pour des tests sans réseau |

Les tests de bout en bout dans un vrai navigateur, avec Panther, arrivent en Junior++Nv4.

## À essayer

1. Ajoutez `firewall: 'login'` à la route de [MeController](../../src/Controller/MeController.php), puis appelez `/api/me` avec un JWT valide. Quel pare-feu répond, et que dit-il ? Lisez `symfony console debug:router api_me`. Retirez l'option.
2. Mettez `firewall: 'inexistant'` à la même route, et appelez-la : lisez l'erreur. Retirez l'option.
3. Lisez les options de `oidc_login` : `symfony console config:dump-reference security | grep -A3 'oidc_login'`.
4. Après une fusion sur `main`, ouvrez l'onglet **Packages** du dépôt sur GitHub, et lisez les étiquettes et les labels de l'image.

## Commandes officielles utilisées

```bash
symfony console debug:router api_me
symfony console debug:firewall
symfony console config:dump-reference security
```

Documentation officielle : [la sécurité de Symfony 8.2](https://symfony.com/doc/8.2/security.html), [l'authentification par jeton d'accès](https://symfony.com/doc/8.2/security/access_token.html) et [le registre de conteneurs de GitHub](https://docs.github.com/en/packages/working-with-a-github-packages-registry/working-with-the-container-registry).

## À retenir

- `#[Route(firewall:)]` choisit un pare-feu par son nom ; inutile quand l'adresse suffit, comme ici.
- `oidc_login` est un flux web, avec redirections et session ; une API mobile utiliserait `access_token` avec le gestionnaire `oidc`.
- Le JWT maison sert à comprendre ce qu'un fournisseur d'identité ferait à sa place.
- L'image est publiée sur GHCR, en `dev` et `sha-…`, jamais `latest` : ce n'est pas une image de production.
- Junior++Nv2 : appeler d'autres API, en parallèle, avec cache, limites, nouvelles tentatives et réponse dégradée.
